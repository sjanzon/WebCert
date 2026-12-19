<?php
declare(strict_types=1);

/**
 * Dateibasierte Mini-CA auf Basis der PHP-OpenSSL-Erweiterung.
 *
 * Ablage:
 *   data/ca/ca.crt, data/ca/ca.key           Root-CA (Schlüssel optional mit Passphrase verschlüsselt)
 *   data/certs/<id>/cert.pem, key.pem, csr.pem, meta.json
 */
final class CertificateAuthority
{
    public const KEY_TYPES = [
        'rsa2048' => ['label' => 'RSA 2048 Bit (maximale Kompatibilität)', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048],
        'rsa3072' => ['label' => 'RSA 3072 Bit', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072],
        'rsa4096' => ['label' => 'RSA 4096 Bit', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 4096],
        'ec256'   => ['label' => 'ECDSA P-256 (schnell, modern)', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'],
        'ec384'   => ['label' => 'ECDSA P-384', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1'],
    ];

    /** Apple-Geräte akzeptieren TLS-Serverzertifikate nur mit maximal 825 Tagen Laufzeit – auch von privaten CAs. */
    public const APPLE_MAX_DAYS = 825;

    private array $tempFiles = [];

    /** @var list<string> IDs der Einträge, die all() nicht lesen konnte */
    private array $damaged = [];

    public function __construct(private readonly string $dir)
    {
        foreach ([$dir, "$dir/ca", "$dir/certs"] as $d) {
            if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
                throw new RuntimeException(t('Verzeichnis {dir} konnte nicht angelegt werden.', ['dir' => $d]));
            }
        }
        if (!is_file("$dir/.htaccess")) {
            @file_put_contents("$dir/.htaccess", "Require all denied\n");
        }
    }

    public function __destruct()
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    // ------------------------------------------------------------------ CA

    public function hasCa(): bool
    {
        return is_file("$this->dir/ca/ca.crt") && is_file("$this->dir/ca/ca.key");
    }

    public function caCertPem(): string
    {
        return $this->read("$this->dir/ca/ca.crt");
    }

    public function caKeyPem(): string
    {
        return $this->read("$this->dir/ca/ca.key");
    }

    public function caKeyEncrypted(): bool
    {
        return str_contains($this->caKeyPem(), 'ENCRYPTED');
    }

    public function caInfo(): array
    {
        return $this->describe($this->caCertPem());
    }

    public function createCa(array $o): void
    {
        if ($this->hasCa()) {
            throw new RuntimeException(t('Es existiert bereits eine CA.'));
        }
        $years = (int)($o['years'] ?? 25);
        if ($years < 1 || $years > 100) {
            throw new RuntimeException(t('Die Laufzeit der CA muss zwischen 1 und 100 Jahren liegen.'));
        }
        $pass = (string)($o['passphrase'] ?? '');
        if ($pass !== '' && $pass !== (string)($o['passphrase2'] ?? '')) {
            throw new RuntimeException(t('Die Passphrasen stimmen nicht überein.'));
        }

        $ext = [
            'basicConstraints'       => 'critical, CA:TRUE, pathlen:0',
            'keyUsage'               => 'critical, keyCertSign, cRLSign',
            'subjectKeyIdentifier'   => 'hash',
            'authorityKeyIdentifier' => 'keyid:always',
        ];
        $constraints = $this->parseNameConstraints((string)($o['name_constraints'] ?? ''));
        if ($constraints) {
            $ext['nameConstraints'] = 'critical, ' . implode(', ', $constraints);
        }

        $dn = $this->buildDn($o);
        $days = (int)(new DateTimeImmutable('today'))->diff(new DateTimeImmutable("today +$years years"))->days;
        $key = $this->newKey((string)($o['key_type'] ?? 'rsa4096'));

        $this->clearErrors();
        $csr = openssl_csr_new($dn, $key, $this->config());
        if ($csr === false) {
            throw $this->error(t('CSR für die CA konnte nicht erzeugt werden'));
        }
        $cert = openssl_csr_sign($csr, null, $key, $days, $this->config($ext), $this->serial());
        if ($cert === false) {
            throw $this->error(t('CA-Zertifikat konnte nicht signiert werden'));
        }

        openssl_x509_export($cert, $certPem);
        $this->storeCa($certPem, $this->exportKey($key, $pass));
    }

    public function importCa(string $certPem, string $keyPem, string $pass): void
    {
        if ($this->hasCa()) {
            throw new RuntimeException(t('Es existiert bereits eine CA.'));
        }
        $this->assertPem($certPem);
        $this->assertPem($keyPem);
        $this->clearErrors();
        $cert = openssl_x509_read($certPem);
        if ($cert === false) {
            throw $this->error(t('Das CA-Zertifikat ist ungültig'));
        }
        $info = $this->describe($certPem);
        if (!$info['isCa']) {
            throw new RuntimeException(t('Das Zertifikat ist kein CA-Zertifikat (basicConstraints CA:TRUE fehlt).'));
        }
        if ($info['keyUsage'] !== null && !str_contains($info['keyUsage'], 'Certificate Sign')) {
            throw new RuntimeException(t('Das CA-Zertifikat darf keine Zertifikate signieren (keyUsage keyCertSign fehlt).'));
        }
        if ($info['validTo'] < time()) {
            throw new RuntimeException(t('Die CA ist abgelaufen.'));
        }
        if (str_contains($keyPem, 'ENCRYPTED') && $pass === '') {
            throw new RuntimeException(t('Der Schlüssel ist verschlüsselt – bitte Passphrase angeben.'));
        }
        $key = openssl_pkey_get_private($keyPem, $pass);
        if ($key === false) {
            throw $this->error(t('Der private Schlüssel konnte nicht gelesen werden (Passphrase falsch?)'));
        }
        if (!openssl_x509_check_private_key($cert, $key)) {
            throw new RuntimeException(t('Zertifikat und privater Schlüssel gehören nicht zusammen.'));
        }
        openssl_x509_export($cert, $normalized);
        $this->storeCa($normalized, $this->exportKey($key, $pass));
    }

    /** Verschlüsselt den CA-Schlüssel mit einer neuen Passphrase; leer = unverschlüsselt speichern. */
    public function changePassphrase(string $current, string $new): void
    {
        $keyPem = $this->exportKey($this->caKey($current), $new);
        // Erst ersetzen, wenn der neu geschriebene Schlüssel nachweislich lesbar ist und zur CA passt
        $check = openssl_pkey_get_private($keyPem, $new);
        if ($check === false || !openssl_x509_check_private_key($this->caCertPem(), $check)) {
            throw $this->error(t('Privater Schlüssel konnte nicht exportiert werden'));
        }
        write_file("$this->dir/ca/ca.key", $keyPem);
    }

    /** Dateien, die zu einer vollständigen Sicherung gehören (auch die von beschädigten Einträgen). */
    private const BACKUP_PATH = '~^(?:ca/ca\.(?:crt|key)|certs/([a-f0-9]{16})/(?:cert\.pem|key\.pem|csr\.pem|meta\.json))$~D';

    /** CA samt allen Zertifikaten und Schlüsseln als verschlüsseltes Archiv. */
    public function backup(string $password): string
    {
        $files = ['ca/ca.crt' => $this->caCertPem(), 'ca/ca.key' => $this->caKeyPem()];
        foreach ($this->ids() as $id) {
            foreach (scandir($this->certDir($id)) ?: [] as $name) {
                $path = "certs/$id/$name";
                if (preg_match(self::BACKUP_PATH, $path)) {
                    $files[$path] = $this->read("$this->dir/$path");
                }
            }
        }
        return Backup::pack($files, $password);
    }

    /** Stellt eine vollständige Sicherung wieder her. Gibt die Anzahl der Zertifikate zurück. */
    public function restore(string $archive, string $password): int
    {
        $this->assertNoCaFiles();
        $files = Backup::unpack($archive, $password);
        $certs = [];
        foreach ($files as $path => $content) {
            if (!preg_match(self::BACKUP_PATH, $path, $m)) {
                throw new RuntimeException(t('Die Sicherung enthält eine unerwartete Datei: {file}', ['file' => $path]));
            }
            if (isset($m[1])) {
                $certs[$m[1]][basename($path)] = $content;
            }
        }
        $caCert = $files['ca/ca.crt'] ?? '';
        $caKey = $files['ca/ca.key'] ?? '';
        $this->assertPem($caCert);
        $this->assertPem($caKey);
        if (!$this->describe($caCert)['isCa']) {
            throw new RuntimeException(t('Das Zertifikat ist kein CA-Zertifikat (basicConstraints CA:TRUE fehlt).'));
        }
        // Bei verschlüsseltem Schlüssel ist die Prüfung ohne Passphrase nicht möglich
        if (!str_contains($caKey, 'ENCRYPTED') && !openssl_x509_check_private_key($caCert, $caKey)) {
            throw new RuntimeException(t('Zertifikat und privater Schlüssel gehören nicht zusammen.'));
        }

        $created = [];
        try {
            foreach ($certs as $id => $contents) {
                $path = $this->certDir((string)$id);
                if (is_dir($path)) {
                    continue; // vorhandene Einträge nicht überschreiben
                }
                if (!@mkdir($path, 0700, true)) {
                    throw new RuntimeException(t('Verzeichnis {dir} konnte nicht angelegt werden.', ['dir' => $path]));
                }
                $created[] = (string)$id;
                foreach ($contents as $name => $content) {
                    write_file("$path/$name", $content);
                }
            }
            $this->storeCa($caCert, $caKey);
        } catch (RuntimeException $e) {
            array_map($this->delete(...), $created);
            throw $e;
        }
        return count($certs);
    }

    public function deleteCa(): void
    {
        // Über die Verzeichnisse statt über all(), damit auch beschädigte Einträge verschwinden
        foreach ($this->ids() as $id) {
            $this->delete($id);
        }
        @unlink("$this->dir/ca/ca.crt");
        @unlink("$this->dir/ca/ca.key");
    }

    // ------------------------------------------------------- Zertifikate

    /** Erzeugt Schlüssel + Zertifikat. Gibt die ID des neuen Zertifikats zurück. */
    public function issue(array $o): string
    {
        $keyType = (string)($o['key_type'] ?? 'rsa2048');
        $sans = $this->collectSans((string)($o['cn'] ?? ''), (string)($o['sans'] ?? ''));
        $dn = $this->buildDn($o);
        $requestedDays = (int)($o['days'] ?? self::APPLE_MAX_DAYS);
        $days = $this->clampDays($requestedDays);
        $this->assertPermitted($sans);
        $caKey = $this->caKey((string)($o['ca_pass'] ?? ''));
        $key = $this->newKey($keyType);

        $this->clearErrors();
        $csr = openssl_csr_new($dn, $key, $this->config());
        if ($csr === false) {
            throw $this->error(t('CSR konnte nicht erzeugt werden'));
        }
        $certPem = $this->sign($csr, $caKey, $days, $this->leafExtensions(str_starts_with($keyType, 'rsa'), !empty($o['client_auth'])), $sans);
        openssl_pkey_export($key, $keyPem, null, $this->config());

        return $this->save($certPem, $keyPem, null, [
            'source'        => 'generated',
            'cn'            => $dn['commonName'],
            'dn'            => $dn,
            'sans'          => $this->sansToStrings($sans),
            'key_type'      => $keyType,
            'client_auth'   => !empty($o['client_auth']),
            'days'          => $requestedDays,
        ]);
    }

    /** Signiert einen extern erzeugten CSR (z. B. von Router, NAS, Drucker). */
    public function signCsr(string $csrPem, array $o): string
    {
        $this->clearErrors();
        $csrPem = trim($csrPem);
        $this->assertPem($csrPem);
        $subject = @openssl_csr_get_subject($csrPem, false);
        $pub = @openssl_csr_get_public_key($csrPem);
        if ($subject === false || $pub === false) {
            throw $this->error(t('Der CSR ist ungültig'));
        }
        $this->assertKeyUsable($pub);
        // Ein CSR kann mehrere CNs enthalten, dann liefert OpenSSL ein Array
        $cns = array_values((array)($subject['commonName'] ?? []));
        $cn = (string)($cns[0] ?? '');
        $moreNames = array_filter(array_slice($cns, 1), fn($name) => $this->classifyName($name) !== null);
        $sans = $this->collectSans($cn, implode("\n", [...$moreNames, (string)($o['sans'] ?? '')]));
        $requestedDays = (int)($o['days'] ?? self::APPLE_MAX_DAYS);
        $days = $this->clampDays($requestedDays);
        $this->assertPermitted($sans);
        $caKey = $this->caKey((string)($o['ca_pass'] ?? ''));
        $isRsa = openssl_pkey_get_details($pub)['type'] === OPENSSL_KEYTYPE_RSA;

        $certPem = $this->sign($csrPem, $caKey, $days, $this->leafExtensions($isRsa, !empty($o['client_auth'])), $sans);

        return $this->save($certPem, null, $csrPem . "\n", [
            'source'      => 'csr',
            'cn'          => $cn !== '' ? $cn : $sans[0][1],
            'sans'        => $this->sansToStrings($sans),
            'key_type'    => null,
            'client_auth' => !empty($o['client_auth']),
            'days'        => $requestedDays,
        ]);
    }

    /** Stellt ein neues Zertifikat mit denselben Parametern aus (neuer Schlüssel, bei CSR derselbe Schlüssel). */
    public function renew(string $id, string $caPass): string
    {
        $cert = $this->get($id);
        $m = $cert['meta'];
        $o = [
            'sans'        => implode("\n", array_map(fn($s) => substr($s, strpos($s, ':') + 1), $m['sans'])),
            'days'        => $m['days'],
            'client_auth' => $m['client_auth'],
            'ca_pass'     => $caPass,
        ];
        if ($m['source'] === 'csr') {
            return $this->signCsr($this->read("$this->dir/certs/$id/csr.pem"), $o);
        }
        return $this->issue($o + $this->dnToForm($m['dn'] ?? ['commonName' => $m['cn']]) + ['key_type' => $m['key_type']]);
    }

    /** @return list<array> */
    public function all(): array
    {
        $list = [];
        $this->damaged = [];
        foreach ($this->ids() as $id) {
            try {
                $list[] = $this->get($id);
            } catch (RuntimeException) {
                $this->damaged[] = $id; // ein defekter Eintrag darf nicht die ganze Übersicht blockieren
            }
        }
        usort($list, fn($a, $b) => $b['meta']['created'] <=> $a['meta']['created']);
        return $list;
    }

    /** @return list<string> IDs der beim letzten Aufruf von all() nicht lesbaren Einträge */
    public function damaged(): array
    {
        return $this->damaged;
    }

    public function get(string $id): array
    {
        $path = $this->certDir($id);
        if (!is_file("$path/meta.json")) {
            throw new RuntimeException(t('Zertifikat nicht gefunden.'));
        }
        $certPem = $this->read("$path/cert.pem");
        $meta = json_decode($this->read("$path/meta.json"), true);
        if (!is_array($meta)) {
            throw new RuntimeException(t('Die Daten dieses Zertifikats sind beschädigt (certs/{id}).', ['id' => $id]));
        }
        return [
            'id'      => $id,
            'meta'    => $meta,
            'info'    => $this->describe($certPem),
            'certPem' => $certPem,
            'hasKey'  => is_file("$path/key.pem"),
        ];
    }

    public function keyPem(string $id): string
    {
        $file = $this->certDir($id) . '/key.pem';
        if (!is_file($file)) {
            throw new RuntimeException(t('Für dieses Zertifikat liegt kein privater Schlüssel vor (per CSR signiert).'));
        }
        return $this->read($file);
    }

    public function delete(string $id): void
    {
        $path = $this->certDir($id);
        foreach (glob("$path/*") ?: [] as $file) {
            unlink($file);
        }
        @rmdir($path);
    }

    public function pkcs12(string $id, string $password): string
    {
        $cert = $this->get($id);
        $this->clearErrors();
        $ok = openssl_pkcs12_export($cert['certPem'], $out, $this->keyPem($id), $password, [
            'extracerts'    => [$this->caCertPem()],
            'friendly_name' => $cert['meta']['cn'],
        ]);
        if (!$ok) {
            throw $this->error(t('PKCS#12-Datei konnte nicht erstellt werden'));
        }
        return $out;
    }

    /** Zerlegt ein Zertifikat in die für die Oberfläche relevanten Angaben. */
    public function describe(string $certPem): array
    {
        $x = openssl_x509_parse($certPem);
        if ($x === false) {
            throw new RuntimeException(t('Zertifikat konnte nicht gelesen werden.'));
        }
        $details = openssl_pkey_get_details(openssl_pkey_get_public($certPem));
        $key = match ($details['type']) {
            OPENSSL_KEYTYPE_EC  => 'ECDSA ' . ($details['ec']['curve_name'] ?? ''),
            OPENSSL_KEYTYPE_RSA => 'RSA ' . $details['bits'] . ' Bit',
            default             => $details['bits'] . ' Bit',
        };
        $sans = isset($x['extensions']['subjectAltName'])
            ? array_map('trim', explode(',', $x['extensions']['subjectAltName']))
            : [];

        return [
            'cn'          => $this->flatten($x['subject']['CN'] ?? ''),
            'subject'     => $x['subject'],
            'issuer'      => $this->flatten($x['issuer']['CN'] ?? ''),
            'serial'      => implode(':', str_split(strtoupper($x['serialNumberHex']), 2)),
            'validFrom'   => $x['validFrom_time_t'],
            'validTo'     => $x['validTo_time_t'],
            'sans'        => str_replace('IP Address:', 'IP:', $sans),
            'key'         => $key,
            'isCa'        => str_contains($x['extensions']['basicConstraints'] ?? '', 'CA:TRUE'),
            'constraints' => $x['extensions']['nameConstraints'] ?? null,
            'keyUsage'    => $x['extensions']['keyUsage'] ?? null,
            'eku'         => $x['extensions']['extendedKeyUsage'] ?? null,
            'sha256'      => implode(':', str_split(strtoupper(openssl_x509_fingerprint($certPem, 'sha256')), 2)),
            'sha1'        => implode(':', str_split(strtoupper(openssl_x509_fingerprint($certPem, 'sha1')), 2)),
        ];
    }

    /** Verbleibende Tage, die ein neues Zertifikat noch gültig sein darf (begrenzt durch die CA-Laufzeit). */
    public function maxLeafDays(): int
    {
        return max(0, intdiv($this->caInfo()['validTo'] - time(), 86400));
    }

    // ------------------------------------------------------------ intern

    private function sign(mixed $csr, OpenSSLAsymmetricKey $caKey, int $days, array $ext, array $sans): string
    {
        $this->clearErrors();
        $cert = openssl_csr_sign($csr, $this->caCertPem(), $caKey, $days, $this->config($ext, $sans), $this->serial());
        if ($cert === false) {
            throw $this->error(t('Zertifikat konnte nicht signiert werden'));
        }
        openssl_x509_export($cert, $pem);
        return $pem;
    }

    private function leafExtensions(bool $rsa, bool $clientAuth): array
    {
        return [
            'basicConstraints'       => 'critical, CA:FALSE',
            'keyUsage'               => 'critical, ' . ($rsa ? 'digitalSignature, keyEncipherment' : 'digitalSignature'),
            'extendedKeyUsage'       => $clientAuth ? 'serverAuth, clientAuth' : 'serverAuth',
            'subjectKeyIdentifier'   => 'hash',
            'authorityKeyIdentifier' => 'keyid, issuer',
        ];
    }

    private function save(string $certPem, ?string $keyPem, ?string $csrPem, array $meta): string
    {
        $id = bin2hex(random_bytes(8));
        $path = $this->certDir($id);
        $meta['created'] = time();
        try {
            if (!@mkdir($path, 0700, true)) {
                throw new RuntimeException(t('Verzeichnis {dir} konnte nicht angelegt werden.', ['dir' => $path]));
            }
            write_file("$path/cert.pem", $certPem);
            if ($keyPem !== null) {
                write_file("$path/key.pem", $keyPem);
            }
            if ($csrPem !== null) {
                write_file("$path/csr.pem", $csrPem);
            }
            write_file("$path/meta.json", json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (RuntimeException $e) {
            $this->delete($id); // nichts Halbfertiges zurücklassen
            throw $e;
        }
        return $id;
    }

    private function storeCa(string $certPem, string $keyPem): void
    {
        $this->assertNoCaFiles();
        $crt = "$this->dir/ca/ca.crt";
        $key = "$this->dir/ca/ca.key";
        write_file($key, $keyPem);
        try {
            write_file($crt, $certPem);
        } catch (RuntimeException $e) {
            @unlink($key);
            throw $e;
        }
    }

    private function assertNoCaFiles(): void
    {
        if ($this->hasCa()) {
            throw new RuntimeException(t('Es existiert bereits eine CA.'));
        }
        if (is_file("$this->dir/ca/ca.crt") || is_file("$this->dir/ca/ca.key")) {
            // Fehlt nur eine der beiden Dateien, die andere auf keinen Fall überschreiben
            throw new RuntimeException(t('Im Datenordner liegt bereits eine unvollständige CA (ca/ca.crt oder ca/ca.key). Bitte die fehlende Datei wiederherstellen oder den Rest von Hand entfernen.'));
        }
    }

    private function caKey(string $pass): OpenSSLAsymmetricKey
    {
        if (!$this->hasCa()) {
            throw new RuntimeException(t('Es wurde noch keine CA erstellt.'));
        }
        if ($this->caKeyEncrypted() && $pass === '') {
            throw new RuntimeException(t('Bitte die Passphrase der CA angeben.'));
        }
        $key = openssl_pkey_get_private($this->caKeyPem(), $pass);
        if ($key === false) {
            $this->clearErrors();
            throw new RuntimeException(t('Die CA-Passphrase ist falsch.'));
        }
        return $key;
    }

    private function exportKey(OpenSSLAsymmetricKey $key, string $pass): string
    {
        $args = $this->config();
        if ($pass !== '') {
            $args += ['encrypt_key' => true, 'encrypt_key_cipher' => OPENSSL_CIPHER_AES_256_CBC];
        }
        if (!openssl_pkey_export($key, $pem, $pass === '' ? null : $pass, $args)) {
            throw $this->error(t('Privater Schlüssel konnte nicht exportiert werden'));
        }
        return $pem;
    }

    private function newKey(string $type): OpenSSLAsymmetricKey
    {
        if (!isset(self::KEY_TYPES[$type])) {
            throw new RuntimeException(t('Unbekannter Schlüsseltyp.'));
        }
        $this->clearErrors();
        $params = self::KEY_TYPES[$type];
        unset($params['label']);
        $key = openssl_pkey_new($params + $this->config());
        if ($key === false) {
            throw $this->error(t('Schlüssel konnte nicht erzeugt werden'));
        }
        return $key;
    }

    private function clampDays(int $days): int
    {
        if ($days < 1) {
            throw new RuntimeException(t('Die Laufzeit muss mindestens 1 Tag betragen.'));
        }
        if (!$this->hasCa()) {
            throw new RuntimeException(t('Es wurde noch keine CA erstellt.'));
        }
        $max = $this->maxLeafDays();
        if ($max < 1) {
            throw new RuntimeException(t('Die CA ist abgelaufen.'));
        }
        return min($days, $max);
    }

    private function buildDn(array $o): array
    {
        $map = [
            'cn' => 'commonName',
            'c'  => 'countryName',
            'st' => 'stateOrProvinceName',
            'l'  => 'localityName',
            'o'  => 'organizationName',
            'ou' => 'organizationalUnitName',
        ];
        $dn = [];
        foreach ($map as $field => $name) {
            $value = trim((string)($o[$field] ?? ''));
            if ($value !== '') {
                $dn[$name] = $value;
            }
        }
        if (!isset($dn['commonName'])) {
            throw new RuntimeException(t('Der Common Name (CN) ist ein Pflichtfeld.'));
        }
        if (isset($dn['countryName'])) {
            $dn['countryName'] = strtoupper($dn['countryName']);
            if (!preg_match('/^[A-Z]{2}$/', $dn['countryName'])) {
                throw new RuntimeException(t('Das Land muss als zweistelliger Code angegeben werden (z. B. DE).'));
            }
        }
        foreach ($dn as $value) {
            if (!preg_match('/^.{1,64}$/us', $value)) {
                throw new RuntimeException(t('Felder des Distinguished Name dürfen höchstens 64 Zeichen lang sein.'));
            }
        }
        return $dn;
    }

    private function dnToForm(array $dn): array
    {
        $map = ['commonName' => 'cn', 'countryName' => 'c', 'stateOrProvinceName' => 'st', 'localityName' => 'l', 'organizationName' => 'o', 'organizationalUnitName' => 'ou'];
        $form = [];
        foreach ($dn as $name => $value) {
            if (isset($map[$name])) {
                $form[$map[$name]] = $value;
            }
        }
        return $form;
    }

    /**
     * SANs aus dem Formular lesen; ist der CN ein Hostname bzw. eine IP, wird er automatisch ergänzt
     * (Browser werten nur noch den SAN aus, nicht den CN).
     *
     * @return list<array{0: 'DNS'|'IP', 1: string}>
     */
    private function collectSans(string $cn, string $input): array
    {
        $entries = preg_split('/[\s,;]+/', $input, -1, PREG_SPLIT_NO_EMPTY);
        $cn = trim($cn);
        if ($cn !== '' && $this->classifyName($cn) !== null) {
            array_unshift($entries, $cn);
        } elseif (preg_match('/^(?=.*[^\x00-\x7F])[^\s.]+(?:\.[^\s.]+)+$/', $cn)) {
            // Sieht aus wie ein Hostname mit Umlauten: nicht stillschweigend aus den SANs weglassen
            throw new RuntimeException(t('Hostnamen mit Umlauten oder Sonderzeichen bitte in Punycode-Schreibweise (xn--…) angeben: {entry}', ['entry' => $cn]));
        }
        $sans = [];
        foreach ($entries as $entry) {
            $type = $this->classifyName($entry);
            if ($type === null) {
                throw new RuntimeException(t('Ungültiger Hostname oder IP-Adresse: {entry}', ['entry' => $entry]));
            }
            $value = $type === 'DNS' ? strtolower($entry) : $entry;
            $sans["$type:$value"] = [$type, $value];
        }
        if (!$sans) {
            throw new RuntimeException(t('Mindestens ein Hostname oder eine IP-Adresse ist erforderlich.'));
        }
        return array_values($sans);
    }

    private function classifyName(string $name): ?string
    {
        if (filter_var($name, FILTER_VALIDATE_IP)) {
            return 'IP';
        }
        $label = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?';
        return preg_match("/^(?:\\*\\.)?$label(?:\\.$label)*$/i", $name) && strlen($name) <= 253 ? 'DNS' : null;
    }

    /** Verhindert Zertifikate, die Browser wegen der Namensbeschränkung der CA ablehnen würden. */
    private function assertPermitted(array $sans): void
    {
        $constraints = $this->caInfo()['constraints'];
        if (!$constraints) {
            return;
        }
        [$permittedBlock, $excludedBlock] = explode('Excluded:', $constraints, 2) + [1 => ''];
        $permitted = $this->parseConstraintBlock($permittedBlock);
        $excluded = $this->parseConstraintBlock($excludedBlock);
        foreach ($sans as [$type, $value]) {
            $matches = fn(string $constraint) => $this->matchesConstraint($type, $value, $constraint);
            if (array_filter($excluded[$type], $matches)) {
                throw new RuntimeException(t('„{value}“ ist durch die Namensbeschränkung der CA ausgeschlossen. Browser würden das Zertifikat ablehnen.', ['value' => $value]));
            }
            // Ohne Eintrag für diesen Namenstyp gibt es keine Beschränkung
            if ($permitted[$type] && !array_filter($permitted[$type], $matches)) {
                throw new RuntimeException(t('„{value}“ liegt außerhalb der Namensbeschränkung der CA ({permitted}). Browser würden das Zertifikat ablehnen.', ['value' => $value, 'permitted' => implode(', ', $permitted[$type])]));
            }
        }
    }

    /** @return array{DNS: list<string>, IP: list<string>} */
    private function parseConstraintBlock(string $block): array
    {
        $result = ['DNS' => [], 'IP' => []];
        preg_match_all('/^\s*(DNS|IP):(\S*)/m', $block, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $type, $value]) {
            $result[$type][] = strtolower($value);
        }
        return $result;
    }

    private function matchesConstraint(string $type, string $value, string $constraint): bool
    {
        if ($type === 'DNS') {
            // "lan" umfasst die Domain selbst und alle Subdomains, ".lan" nur Subdomains, "" alles
            return $constraint === '' || $value === $constraint || str_ends_with($value, '.' . ltrim($constraint, '.'));
        }
        [$net, $mask] = array_map('inet_pton', explode('/', $constraint, 2));
        $ip = inet_pton($value);
        return strlen($ip) === strlen($net) && ($ip & $mask) === ($net & $mask);
    }

    private function sansToStrings(array $sans): array
    {
        return array_map(fn($s) => "$s[0]:$s[1]", $sans);
    }

    /** "lan", "home.arpa", "192.168.0.0/16", "fd00::/8" → OpenSSL-Syntax für nameConstraints */
    private function parseNameConstraints(string $input): array
    {
        $result = [];
        foreach (preg_split('/[\s,;]+/', $input, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            if (str_contains($entry, '/')) {
                [$ip, $prefix] = explode('/', $entry, 2);
                $bin = @inet_pton($ip);
                $bits = strlen((string)$bin) * 8;
                if ($bin === false || !ctype_digit($prefix) || (int)$prefix > $bits) {
                    throw new RuntimeException(t('Ungültiges Netz in den Namensbeschränkungen: {entry}', ['entry' => $entry]));
                }
                $mask = str_repeat("\xff", intdiv((int)$prefix, 8));
                if ((int)$prefix % 8) {
                    $mask .= chr((0xff << (8 - (int)$prefix % 8)) & 0xff);
                }
                $mask = str_pad($mask, $bits / 8, "\0");
                $result[] = 'permitted;IP:' . inet_ntop($bin & $mask) . '/' . inet_ntop($mask);
            } else {
                $domain = ltrim(strtolower($entry), '.');
                if ($this->classifyName($domain) !== 'DNS' || str_contains($domain, '*')) {
                    throw new RuntimeException(t('Ungültige Domain in den Namensbeschränkungen: {entry}', ['entry' => $entry]));
                }
                $result[] = "permitted;DNS:$domain";
            }
        }
        return $result;
    }

    /** Schreibt eine temporäre OpenSSL-Konfiguration (nötig für Extensions/SAN und unter Windows ohne openssl.cnf). */
    private function config(array $ext = [], array $sans = []): array
    {
        // default_bits: PHP prüft die Mindestlänge auch bei EC-Schlüsseln, ohne Wert schlägt openssl_pkey_new() fehl
        $lines = ['[ req ]', 'distinguished_name = req_dn', 'default_bits = 2048', '', '[ req_dn ]', '', '[ ext ]'];
        foreach ($ext as $name => $value) {
            $lines[] = "$name = $value";
        }
        if ($sans) {
            $lines[] = 'subjectAltName = @alt_names';
            $lines[] = '';
            $lines[] = '[ alt_names ]';
            $counter = ['DNS' => 0, 'IP' => 0];
            foreach ($sans as [$type, $value]) {
                $lines[] = sprintf('%s.%d = %s', $type, ++$counter[$type], $value);
            }
        }
        $file = tempnam(sys_get_temp_dir(), 'webcert');
        file_put_contents($file, implode("\n", $lines) . "\n");
        $this->tempFiles[] = $file;

        $args = ['config' => $file, 'digest_alg' => 'sha256'];
        if ($ext || $sans) {
            $args['x509_extensions'] = 'ext';
        }
        return $args;
    }

    private function serial(): int
    {
        return random_int(1, PHP_INT_MAX);
    }

    /** Nur PEM-Text zulassen: Die OpenSSL-Funktionen würden sonst auch "file://"-Pfade auf dem Server öffnen. */
    private function assertPem(string $pem): void
    {
        if (!str_contains($pem, '-----BEGIN') || str_starts_with(ltrim($pem), 'file:')) {
            throw new RuntimeException(t('Der Inhalt ist kein gültiges PEM (-----BEGIN … fehlt).'));
        }
    }

    /** Lehnt Schlüssel ab, mit denen Browser das fertige Zertifikat nicht akzeptieren würden. */
    private function assertKeyUsable(OpenSSLAsymmetricKey $key): void
    {
        $details = openssl_pkey_get_details($key);
        $ok = match ($details['type']) {
            OPENSSL_KEYTYPE_RSA => $details['bits'] >= 2048,
            OPENSSL_KEYTYPE_EC  => true,
            default             => false,
        };
        if (!$ok) {
            throw new RuntimeException(t('Der Schlüssel im CSR wird von Browsern nicht akzeptiert. Nötig ist RSA mit mindestens 2048 Bit oder ECDSA.'));
        }
    }

    /** @return list<string> */
    private function ids(): array
    {
        return array_values(preg_grep('/^[a-f0-9]{16}$/', scandir("$this->dir/certs") ?: []));
    }

    private function certDir(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
            throw new RuntimeException(t('Ungültige Zertifikats-ID.'));
        }
        return "$this->dir/certs/$id";
    }

    private function read(string $file): string
    {
        $content = @file_get_contents($file);
        if ($content === false) {
            throw new RuntimeException(t('Datei konnte nicht gelesen werden: {file}', ['file' => basename($file)]));
        }
        return $content;
    }

    private function flatten(string|array $value): string
    {
        return is_array($value) ? implode(', ', $value) : $value;
    }

    private function clearErrors(): void
    {
        while (openssl_error_string() !== false);
    }

    private function error(string $message): RuntimeException
    {
        $details = [];
        while (($e = openssl_error_string()) !== false) {
            $details[] = $e;
        }
        return new RuntimeException($message . ($details ? ': ' . implode('; ', $details) : '.'));
    }
}
