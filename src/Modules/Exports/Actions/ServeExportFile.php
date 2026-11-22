<?php

declare(strict_types=1);

namespace Modules\Exports\Actions;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Modules\Exports\Enums\ExportStatus;
use Modules\Exports\Models\Export;
use Modules\Exports\Services\ExportSource;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signed file (the signature is checked by the route). Re-checked at every download: the link names the requester,
 * who is still active and may still open the list with the same filters (403 otherwise); expired → 410.
 */
final readonly class ServeExportFile
{
    public function __construct(private ExportSource $source, private AuditLogger $audit) {}

    public function handle(Export $export, string $by): Response
    {
        $user = User::query()->find($by);

        if ($by !== $export->user_id || ! $user instanceof User || ! $user->is_active) {
            throw new AccessDeniedHttpException(__('exports.forbidden'));
        }

        if ($export->currentStatus() === ExportStatus::Expired) {
            throw new GoneHttpException(__('exports.expired'));
        }

        $path = $export->file_path;

        if ($export->status !== ExportStatus::Done || $path === null || ! Storage::disk('local')->exists($path)) {
            throw new NotFoundHttpException;
        }

        if (! $this->source->mayExport($user, $export->list_key) || ! $this->stillGiven($user, $export, $path)) {
            throw new AccessDeniedHttpException(__('exports.forbidden'));
        }

        $this->audit->record(AuditAction::ExportDownloaded, $export, meta: [
            'list' => $export->list_key->value,
            'format' => $export->format->value,
        ], actorUserId: $user->id);

        $name = 'export-'.str_replace('_', '-', $export->list_key->value).'-'.$export->created_at->format('Ymd-His').'.'.$export->format->value;

        $content = Storage::disk('local')->get($path);

        if ($content === null) {
            throw new NotFoundHttpException;
        }

        // Export files are small (at most 50,000 rows), so the body is sent whole.
        return new Response($content, 200, [
            'Content-Type' => $export->format->mimeType(),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The list (or report source) still gives the requester, with the stored filters, every row the file was built
     * from: a scope that shrank or a filter that left the scope since then refuses the stale file (never served).
     */
    private function stillGiven(User $user, Export $export, string $path): bool
    {
        $now = $this->source->keys($user, $export->list_key, $export->filterValues(), app()->getLocale());

        if ($now === null) {
            return false;
        }

        $stored = Storage::disk('local')->get(ExportSource::keysPath($path));
        $built = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($built) && array_diff($built, $now) === [];
    }
}
