<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Language of the public pages a participant opens: what they picked, else what their phone or computer uses.
 * Spanish for Spanish devices, English for the rest of the world. Staff pages stay in Spanish.
 */
final class VisitorLanguage
{
    public const COOKIE = 'idioma';

    public const ALL = ['es', 'en'];

    public static function of(Request $request): string
    {
        foreach ([$request->query('idioma'), $request->cookie(self::COOKIE)] as $picked) {
            if (in_array($picked, self::ALL, true)) {
                return $picked;
            }
        }

        // No header at all (link previews, old browsers): Spanish, most of the fair's public.
        $languages = $request->getLanguages();
        if ($languages === []) {
            return 'es';
        }

        return $request->getPreferredLanguage(['es', 'en']) === 'es' && str_starts_with(strtolower($languages[0]), 'es') ? 'es' : 'en';
    }
}
