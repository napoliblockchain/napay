<?php

namespace app\components;

use Yii;

/**
 * Difese della registrazione contro i bot (SIP-048), senza limiti per IP:
 * - campo nascosto: invisibile alle persone, i bot lo compilano;
 * - tempo minimo: il modulo porta l'ora in cui è stato mostrato, firmata dal server; un invio troppo rapido,
 *   con l'ora alterata o con un modulo troppo vecchio viene scartato.
 * Chi viene scartato riceve la stessa risposta di una registrazione riuscita: il bot non impara nulla.
 */
final class SignupGuard
{
    /** nome del campo nascosto (fuori da SignupForm: un nome che i bot compilano volentieri) */
    public const HONEYPOT = 'website';
    /** nome del campo con l'ora firmata */
    public const TOKEN = 'signup_ts';
    /** secondi minimi tra modulo mostrato e invio (SIGNUP_MIN_SECONDS, 0 = spento) */
    public const DEFAULT_MIN_SECONDS = 3;
    /** un modulo più vecchio di così va ricaricato */
    public const MAX_AGE = 6 * 3600;

    /** Ora attuale firmata, da mettere nel modulo. */
    public static function token(?int $now = null): string
    {
        return Yii::$app->security->hashData((string) ($now ?? time()), self::key());
    }

    /**
     * Motivo dello scarto, null se l'invio sembra di una persona.
     * @return 'honeypot'|'token'|'too_fast'|'expired'|null
     */
    public static function reject($honeypot, $token, ?int $now = null): ?string
    {
        $now ??= time();
        if (!is_string($honeypot) || $honeypot !== '') {
            return 'honeypot';
        }
        $issued = is_string($token) && strlen($token) <= 256 ? Yii::$app->security->validateData($token, self::key()) : false;
        if (!is_string($issued) || preg_match('/^[1-9][0-9]{0,11}$/D', $issued) !== 1 || (int) $issued > $now) {
            return 'token';
        }
        $elapsed = $now - (int) $issued;
        if ($elapsed < self::minSeconds()) {
            return 'too_fast';
        }
        return $elapsed > self::MAX_AGE ? 'expired' : null;
    }

    public static function minSeconds(): int
    {
        $value = function_exists('env') ? env('SIGNUP_MIN_SECONDS') : getenv('SIGNUP_MIN_SECONDS');
        if ($value === null || $value === false || $value === '') {
            return self::DEFAULT_MIN_SECONDS;
        }
        return preg_match('/^[0-9]{1,2}$/D', (string) $value) === 1 ? (int) $value : self::DEFAULT_MIN_SECONDS;
    }

    /** chiave di firma derivata dalla chiave dei cookie, separata per questo uso */
    private static function key(): string
    {
        return hash_hmac('sha256', 'napay-signup-guard', (string) Yii::$app->request->cookieValidationKey);
    }
}
