<?php
declare(strict_types=1);

/**
 * Verschlüsseltes Archiv für die vollständige Sicherung.
 *
 * Bewusst kein eigenes Format, sondern ein tar.gz im Format von "openssl enc". Es lässt sich also
 * auch ohne WebCert entpacken:
 *
 *   openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -md sha256 -in sicherung.tar.gz.enc | tar xz
 */
final class Backup
{
    private const ITERATIONS = 600000;
    private const MAGIC = 'Salted__';
    private const MAX_UNPACKED = 64 * 1024 * 1024;

    /** @param array<string, string> $files Pfad => Inhalt */
    public static function pack(array $files, string $password): string
    {
        $tar = '';
        foreach ($files as $path => $content) {
            $tar .= self::tarHeader($path, strlen($content)) . $content . str_repeat("\0", -strlen($content) & 511);
        }
        $salt = random_bytes(8);
        [$key, $iv] = self::derive($password, $salt);
        $encrypted = openssl_encrypt(gzencode($tar . str_repeat("\0", 1024)), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($encrypted === false) {
            throw new RuntimeException(t('Die Sicherung konnte nicht verschlüsselt werden.'));
        }
        return self::MAGIC . $salt . $encrypted;
    }

    /** @return array<string, string> Pfad => Inhalt; die Pfade muss der Aufrufer prüfen */
    public static function unpack(string $data, string $password): array
    {
        if (!str_starts_with($data, self::MAGIC)) {
            throw new RuntimeException(t('Die Datei ist keine vollständige WebCert-Sicherung.'));
        }
        [$key, $iv] = self::derive($password, substr($data, 8, 8));
        $gz = openssl_decrypt(substr($data, 16), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        $tar = $gz === false ? false : @gzdecode($gz, self::MAX_UNPACKED);
        if ($tar === false) {
            throw new RuntimeException(t('Das Passwort der Sicherung ist falsch oder die Datei ist beschädigt.'));
        }

        $files = [];
        for ($pos = 0; $pos + 512 <= strlen($tar) && $tar[$pos] !== "\0"; $pos += 512 + $size + (-$size & 511)) {
            $header = substr($tar, $pos, 512);
            $size = (int)octdec(trim(substr($header, 124, 12), "\0 "));
            $files[rtrim(substr($header, 0, 100), "\0")] = substr($tar, $pos + 512, $size);
        }
        return $files;
    }

    /** @return array{0: string, 1: string} Schlüssel und IV wie bei "openssl enc -pbkdf2" */
    private static function derive(string $password, string $salt): array
    {
        $bytes = hash_pbkdf2('sha256', $password, $salt, self::ITERATIONS, 48, true);
        return [substr($bytes, 0, 32), substr($bytes, 32)];
    }

    private static function tarHeader(string $path, int $size): string
    {
        if (strlen($path) > 100) {
            throw new LengthException("Pfad zu lang: $path");
        }
        $header = pack('a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
            $path, '0000600', '0000000', '0000000', sprintf('%011o', $size), sprintf('%011o', time()),
            '        ', '0', '', 'ustar', '00', '', '', '0000000', '0000000', '', '');
        return substr_replace($header, sprintf("%06o\0 ", array_sum(unpack('C*', $header))), 148, 8);
    }
}
