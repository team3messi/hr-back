<?php

declare(strict_types=1);

namespace Modules\Exports\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Exports\Enums\ExportFormat;
use Modules\Exports\Enums\ExportList;
use Modules\Exports\Enums\ExportStatus;
use Modules\Exports\Jobs\RunExportJob;
use Modules\Exports\Models\Export;
use Modules\Exports\Services\ExportSource;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * POST exports: allowed exactly when the requester may call the list with these filters now (the list's own route
 * answers the first page), then queued (Q4) for xlsx / pdf; V31 `json` is answered at once by ExportRowsAsJson with
 * the same checks. Q5(c): 5 accepted exports (any format) per user per 10 minutes.
 */
final readonly class RequestExport
{
    public const int PER_WINDOW = 5;

    public const int WINDOW_SECONDS = 600;

    /** Paging parameters belong to the export, not to the stored filters. */
    private const array PAGING = ['page', 'per_page', 'cursor'];

    public function __construct(private ExportSource $source, private AuditLogger $audit) {}

    /** @param  array<string, mixed>  $filters */
    public function handle(User $user, ExportList $list, ExportFormat $format, array $filters): Export
    {
        $filters = $this->check($user, $list, $format, $filters);

        return $this->throttled($user, fn (): Export => $this->create($user, $list, $format, $filters));
    }

    /**
     * The checks every export passes before it runs (mayExport, format, filters): returns the normalized filters.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function check(User $user, ExportList $list, ExportFormat $format, array $filters): array
    {
        if (! $this->source->mayExport($user, $list)) {
            throw new AuthorizationException(__('exports.forbidden'));
        }

        if (! in_array($format, $list->formats(), true)) {
            throw ValidationException::withMessages(['format' => __('validation.in', ['attribute' => 'format'])]);
        }

        $filters = $this->normalize($list, $filters);
        $unknown = $this->source->unknownFilters($user, $list, $filters);

        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys(
                array_map(fn (string $key): string => "filters.{$key}", $unknown),
                __('exports.unknown_filter'),
            ));
        }

        return $filters;
    }

    /**
     * Q5(c): 5 accepted exports (any format, V31 json included) per user per 10 minutes. The slot is RESERVED
     * atomically before the (slow) work, so requests arriving meanwhile see it; a request refused afterwards (403 /
     * 422) gives its slot back.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function throttled(User $user, callable $work): mixed
    {
        $limiter = 'exports:'.$user->id;

        if (RateLimiter::hit($limiter, self::WINDOW_SECONDS) > self::PER_WINDOW) {
            RateLimiter::increment($limiter, self::WINDOW_SECONDS, -1);

            throw new ThrottleRequestsException(__('exports.too_many'), null, ['Retry-After' => (string) RateLimiter::availableIn($limiter)]);
        }

        try {
            return $work();
        } catch (Throwable $e) {
            RateLimiter::increment($limiter, self::WINDOW_SECONDS, -1);

            throw $e;
        }
    }

    /**
     * The list's own answer for these filters, now: 200 goes on; 422 → its errors under `filters.*`; 404 (a record of
     * the list's path, e.g. an employee, outside your scope: A.18) → 404; else 403.
     *
     * @param  array<string, mixed>  $filters
     */
    public function probe(User $user, ExportList $list, array $filters): void
    {
        $probe = $this->source->probe($user, $list, $filters);

        if ($probe['status'] === 422) {
            throw ValidationException::withMessages($this->filterErrors($probe['body']));
        }

        if ($probe['status'] === 404) {
            throw new NotFoundHttpException;
        }

        if ($probe['status'] !== 200) {
            throw new AuthorizationException(__('exports.forbidden'));
        }
    }

    /** @param  array<string, mixed>  $filters */
    private function create(User $user, ExportList $list, ExportFormat $format, array $filters): Export
    {
        if ($format === ExportFormat::Json) {
            throw new LogicException('A JSON export is answered at once (ExportRowsAsJson), never queued.');
        }

        $this->probe($user, $list, $filters);

        $export = Export::query()->create([
            'user_id' => $user->id,
            'list_key' => $list,
            'format' => $format,
            'filters' => $filters,
            'status' => ExportStatus::Queued,
        ]);

        $this->audit->record(AuditAction::ExportRequested, $export, meta: [
            'list' => $list->value,
            'format' => $format->value,
            'filters' => $filters,
            'row_count' => null,
        ], actorUserId: $user->id);

        // Payload = the export id (+ the request's language); the job reads the stored filters and re-checks the requester (M-12).
        RunExportJob::dispatch($export->id, app()->getLocale());

        return $export;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function normalize(ExportList $list, array $filters): array
    {
        $filters = array_filter(
            array_diff_key($filters, array_flip(self::PAGING)),
            fn (mixed $value): bool => $value !== null && $value !== '' && $value !== [],
        );
        ksort($filters);
        $errors = [];

        foreach ($list->requiredFiltersFor($filters) as $key) {
            if (! array_key_exists($key, $filters)) {
                $errors["filters.{$key}"] = __('validation.required', ['attribute' => $key]);
            }
        }

        foreach ($list->pathFilters() as $key) {
            if (array_key_exists($key, $filters) && ! (is_string($filters[$key]) && Str::isUuid($filters[$key]))) {
                $errors["filters.{$key}"] = __('validation.uuid', ['attribute' => $key]);
            }
        }

        if ($list === ExportList::ReportContractsEnding && array_key_exists('days', $filters)
            && filter_var($filters['days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]) === false) {
            $errors['filters.days'] = __('validation.between.numeric', ['attribute' => 'days', 'min' => 1, 'max' => 365]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $filters;
    }

    /**
     * The list's own validation errors, under `filters.*`.
     *
     * @param  array<mixed>  $body
     * @return array<string, list<string>>
     */
    public function filterErrors(array $body): array
    {
        $errors = [];
        $listErrors = isset($body['errors']) && is_array($body['errors']) ? $body['errors'] : [];

        foreach ($listErrors as $key => $messages) {
            $errors['filters.'.$key] = array_values(array_filter(is_array($messages) ? $messages : [$messages], 'is_string'));
        }

        return $errors === [] ? ['filters' => [__('exports.invalid_filters')]] : $errors;
    }
}
