<?php

namespace App\Filament\Resources\WorldResource\Pages;

use App\Models\World;
use Illuminate\Validation\ValidationException;

/**
 * Turns the model's publishability gate into a readable form error
 * instead of letting the DomainException surface as a 500. The model
 * hook stays the final enforcement; this only improves the message.
 * On create there are no curated products yet (the relation manager
 * lives on the edit page), so creating directly as 'published' is
 * always refused: save the draft, curate, then publish.
 */
trait GuardsWorldPublishing
{
    /**
     * @param  array<string, mixed>  $data  form data about to be saved
     * @param  World|null  $existing  record being edited, null on create
     */
    protected function guardWorldPublishing(array $data, ?World $existing): void
    {
        if (($data['status'] ?? null) !== 'published') {
            return;
        }

        $candidate = $existing !== null ? clone $existing : new World;
        $candidate->fill($data);

        $reasons = $candidate->publishabilityReasons();
        if ($reasons === []) {
            return;
        }

        $messages = [];
        if (in_array(World::REASON_TITLES_INCOMPLETE, $reasons, true)) {
            $messages[] = 'العنوانين (عربي وإنجليزي) مطلوبين قبل النشر.';
        }
        if (in_array(World::REASON_HERO_UNDOCUMENTED, $reasons, true)) {
            $messages[] = 'صورة الغلاف لازم تكون موثّقة (الرابط + المصدر + الترخيص) قبل النشر.';
        }
        if (in_array(World::REASON_HERO_ALT_MISSING, $reasons, true)) {
            $messages[] = 'النص البديل لصورة الغلاف (alt) مطلوب بالعربي والإنجليزي قبل النشر.';
        }
        if (in_array(World::REASON_EMPTY, $reasons, true)) {
            $messages[] = 'العالم الفاضي ما يتنشرش: احفظه مسودة، رتّب منتجات نشطة فيه يدويًا، وبعدين انشر.';
        }

        throw ValidationException::withMessages(['status' => $messages]);
    }
}
