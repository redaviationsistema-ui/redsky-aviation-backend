<?php

namespace App\Servicios\EmptyLegs;

use App\Modelos\Usuario;
use Illuminate\Support\Str;

class EmptyLegNotificationPresenter
{
    public function present(string $type, Usuario $recipient): array
    {
        $preferred = strtolower(str_replace('-', '_', (string) ($recipient->getAttribute('locale') ?? '')));
        $locale = in_array($preferred, ['en', 'es_mx'], true)
            ? ($preferred === 'es_mx' ? 'es_MX' : 'en')
            : (str_starts_with((string) config('app.locale'), 'es') ? 'es_MX' : 'en');
        $key = Str::of($type)->after('empty_legs.')->replace('.', '_')->toString();
        $translation = __('empty_legs.notifications.'.$key, [], $locale);

        if (! is_array($translation) || ! isset($translation['title'], $translation['message'])) {
            $translation = __('empty_legs.notifications.generic', [], $locale);
        }

        return ['locale' => $locale, 'title' => $translation['title'], 'message' => $translation['message']];
    }
}
