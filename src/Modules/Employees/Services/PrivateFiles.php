<?php

declare(strict_types=1);

namespace Modules\Employees\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Employee photos and contract files: stored on the private disk and handed out as
 * short-lived signed URLs, so the frontend can use them in <img src> / links.
 */
final class PrivateFiles
{
    public const string DISK = 'local';

    public const int URL_MINUTES = EnsureSignedRequesterUsable::LINK_MINUTES;

    public function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * Stores the upload under $directory with a random name; returns the stored path. The extension comes
     * from the detected content type, never from the client's file name.
     */
    public function store(UploadedFile $file, string $directory): string
    {
        $extension = $file->extension() ?? 'bin';
        $path = $file->storeAs($directory, Str::uuid7()->toString().'.'.$extension, self::DISK);

        if ($path === false) {
            throw new RuntimeException("Could not store the uploaded file in {$directory}.");
        }

        return $path;
    }

    /** Deletes a stored file (e.g. a new upload whose database update failed). */
    public function delete(string $path): void
    {
        $this->disk()->delete($path);
    }

    /**
     * Prevents browsers from guessing another content type (e.g. rendering an upload as HTML) and from keeping the
     * file on disk (RC-02: shared office PCs).
     *
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     */
    public function hardened(Response $response): Response
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * A temporary signed URL for the named route, valid for URL_MINUTES.
     *
     * @param  array<string, mixed>  $parameters
     * @return array{url: string, expires_at: string}
     */
    public function temporaryUrl(string $routeName, array $parameters): array
    {
        $expiresAt = Carbon::now()->addMinutes(self::URL_MINUTES);

        return [
            'url' => URL::temporarySignedRoute($routeName, $expiresAt, $parameters),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
