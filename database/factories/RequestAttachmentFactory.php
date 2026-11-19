<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\Requests\Models\FaultReport;
use Modules\Requests\Models\RequestAttachment;

/**
 * Record only: the file itself is not written (tests that download it put a file on the faked disk first).
 *
 * @extends Factory<RequestAttachment>
 */
class RequestAttachmentFactory extends Factory
{
    protected $model = RequestAttachment::class;

    public function definition(): array
    {
        return [
            'attachable_type' => (new FaultReport)->getMorphClass(),
            'attachable_id' => FaultReport::factory(),
            'file_path' => fn (array $attributes): string => 'request-attachments/'.$attributes['attachable_id'].'/'.Str::uuid7()->toString().'.png',
            'original_name' => 'photo.png',
            'mime_type' => 'image/png',
            'size_bytes' => 1024,
            'restricted' => false,
            'uploaded_by_user_id' => null,
            'employee_document_id' => null,
        ];
    }

    /** Attach to any model (fault report, leave request, administrative need, ...). */
    public function attachedTo(Model $attachable): static
    {
        return $this->state(fn (): array => [
            'attachable_type' => $attachable->getMorphClass(),
            'attachable_id' => $attachable->getKey(),
        ]);
    }

    public function restricted(): static
    {
        return $this->state(fn (): array => ['restricted' => true]);
    }

    public function pdf(): static
    {
        return $this->state(fn (): array => [
            'file_path' => fn (array $attributes): string => 'request-attachments/'.$attributes['attachable_id'].'/'.Str::uuid7()->toString().'.pdf',
            'original_name' => 'report.pdf',
            'mime_type' => 'application/pdf',
        ]);
    }
}
