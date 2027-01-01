<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use Illuminate\Http\Request;

/**
 * Explicit API locale resolution (PHASE 05, frontend /en /ar from phase 0).
 *
 * Precedence:
 *   1. ?locale=ar|en query parameter (explicit; frontend route locale)
 *   2. X-Locale: ar|en header (explicit)
 *   3. Accept-Language, first supported tag (ar-EG -> ar, en-US -> en)
 *   4. Default 'ar' (existing catalogue is Arabic-first)
 *
 * An explicit but unsupported locale is a 422 INVALID_LOCALE, never a
 * silent fallback — the frontend must learn its locale contract broke.
 * An unsupported Accept-Language is ignored (browsers send many tags).
 * The resolved locale is echoed in responses as "locale".
 */
final class LocaleResolver
{
    public const SUPPORTED = ['ar', 'en'];
    public const DEFAULT_LOCALE = 'ar';

    public static function resolve(Request $request): string
    {
        $explicit = $request->query('locale') ?? $request->header('X-Locale');
        if ($explicit !== null && trim((string) $explicit) !== '') {
            $locale = strtolower(trim((string) $explicit));
            if (! in_array($locale, self::SUPPORTED, true)) {
                throw new SaveraApiException(
                    'INVALID_LOCALE',
                    'اللغة المطلوبة مش مدعومة.',
                    422,
                    ['supported' => self::SUPPORTED]
                );
            }
            $request->attributes->set('savera_locale', $locale);

            return $locale;
        }

        $accept = (string) $request->header('Accept-Language', '');
        foreach (explode(',', $accept) as $part) {
            $tag = strtolower(trim(explode(';', trim($part))[0]));
            $primary = explode('-', $tag)[0];
            if (in_array($primary, self::SUPPORTED, true)) {
                $request->attributes->set('savera_locale', $primary);

                return $primary;
            }
        }

        $request->attributes->set('savera_locale', self::DEFAULT_LOCALE);

        return self::DEFAULT_LOCALE;
    }

    /** Locale already resolved for this request, or the default. */
    public static function current(Request $request): string
    {
        $locale = $request->attributes->get('savera_locale');

        return is_string($locale) && in_array($locale, self::SUPPORTED, true)
            ? $locale
            : self::DEFAULT_LOCALE;
    }
}
