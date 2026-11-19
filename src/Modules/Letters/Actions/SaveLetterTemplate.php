<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Models\LetterTemplate;

/**
 * Creates or updates a letter template (G1, audited through the model). One ACTIVE template per kind: activating one
 * deactivates the others of its kind in the same transaction. Issued letters are not affected (their text is frozen).
 */
final class SaveLetterTemplate
{
    /** @param  array{kind?: LetterKind, name_ar?: string, name_en?: string|null, body_ar?: string, body_en?: string|null, is_active?: bool}  $data */
    public function handle(?LetterTemplate $template, array $data, string $userId): LetterTemplate
    {
        return DB::transaction(function () use ($template, $data, $userId): LetterTemplate {
            $template ??= new LetterTemplate(['is_active' => true]);
            $template->fill([...$data, 'updated_by_user_id' => $userId]);

            if ($template->is_active) {
                // Serializes activations of the same kind (also when none is active yet, so no row lock exists).
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['letter_template:'.$template->kind->value]);

                LetterTemplate::query()
                    ->where('kind', $template->kind)
                    ->where('is_active', true)
                    ->when($template->exists, fn ($q) => $q->whereKeyNot($template->id))
                    ->lockForUpdate()
                    ->get()
                    ->each(fn (LetterTemplate $other) => $other->update(['is_active' => false, 'updated_by_user_id' => $userId]));
            }

            $template->save();

            return $template;
        });
    }
}
