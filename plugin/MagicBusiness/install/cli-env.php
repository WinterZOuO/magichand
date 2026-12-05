<?php
/**
 * Required first by every MagicBusiness command-line script, before AVideo is loaded.
 *
 * Why: in the PHP CLI, $_SERVER and $_ENV carry the whole container environment, passwords included. AVideo core
 * logs $_SERVER verbatim when a call is slow (TimeLogEnd -> _error_log, e.g. clearCache() waiting on the Live stats
 * service), which printed the admin and database passwords to the terminal.
 *
 * This removes secret-looking entries from $_SERVER and $_ENV only. The process environment is untouched, so
 * getenv() still returns them for the code that needs them (payment providers, database bootstrap).
 */
if (PHP_SAPI !== 'cli') {
    return;
}

$magichandSecretKey = '/(PASS(WORD)?|SECRET|TOKEN|_KEY$|PRIVATE|CREDENTIAL)/i';
foreach (array_keys($_SERVER) as $magichandKey) {
    if (is_string($magichandKey) && preg_match($magichandSecretKey, $magichandKey)) {
        unset($_SERVER[$magichandKey]);
    }
}
foreach (array_keys($_ENV) as $magichandKey) {
    if (is_string($magichandKey) && preg_match($magichandSecretKey, $magichandKey)) {
        unset($_ENV[$magichandKey]);
    }
}
unset($magichandSecretKey, $magichandKey);
