<div class="narrow wide">
    <div class="page-head"><h1><?= t('Einstellungen') ?></h1></div>

    <form method="post" class="card">
        <?= csrf_field() ?>
        <input type="hidden" name="mode" value="password">
        <h2 class="card-title"><?= t('Passwort der Oberfläche ändern') ?></h2>
        <label><?= t('Aktuelles Passwort') ?>
            <input type="password" name="current" required autocomplete="current-password">
        </label>
        <div class="grid-2">
            <label><?= t('Neues Passwort') ?> <input type="password" name="password" minlength="8" required autocomplete="new-password"></label>
            <label><?= t('Neues Passwort wiederholen') ?> <input type="password" name="password2" minlength="8" required autocomplete="new-password"></label>
        </div>
        <p class="hint"><?= t('Alle anderen Geräte und Browser werden dabei abgemeldet.') ?></p>
        <button class="btn btn-primary"><?= t('Passwort ändern') ?></button>
    </form>

    <?php if ($hasCa): ?>
        <form method="post" class="card">
            <?= csrf_field() ?>
            <input type="hidden" name="mode" value="passphrase">
            <h2 class="card-title"><?= $encrypted ? t('Passphrase der CA ändern') : t('CA-Schlüssel mit Passphrase schützen') ?></h2>
            <?php if ($encrypted): ?>
                <label><?= t('Aktuelle Passphrase') ?>
                    <input type="password" name="current" required autocomplete="off">
                </label>
            <?php endif ?>
            <div class="grid-2">
                <label><?= t('Neue Passphrase') ?> <input type="password" name="passphrase" autocomplete="new-password"></label>
                <label><?= t('Neue Passphrase wiederholen') ?> <input type="password" name="passphrase2" autocomplete="new-password"></label>
            </div>
            <?php if ($encrypted): ?>
                <label class="check"><input type="checkbox" name="remove" value="1"> <?= t('Passphrase entfernen und den CA-Schlüssel unverschlüsselt speichern (nicht empfohlen)') ?></label>
            <?php endif ?>
            <p class="hint"><?= t('Das CA-Zertifikat bleibt dabei gleich, auf den Geräten ist nichts zu tun. Bereits heruntergeladene Sicherungen behalten die bisherige Passphrase – lade danach am besten eine neue Sicherung herunter.') ?></p>
            <button class="btn btn-primary"><?= $encrypted ? t('Passphrase ändern') : t('Passphrase setzen') ?></button>
        </form>
    <?php endif ?>
</div>
