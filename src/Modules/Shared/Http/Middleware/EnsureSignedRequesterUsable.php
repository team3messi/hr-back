<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Http\Request;
use Modules\Identity\Models\User;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Security audit L-A3: a signed file link (no token; the signature names the requester in `by`) opens only while that
 * requester's account is usable, by the same rule as `account.usable`: active, and no temporary password waiting to be
 * changed (an admin reset), and the link was minted with their CURRENT password (the signed `pw` stamp, and, as a
 * second check, not issued before password_changed_at). Without this a
 * link minted before a reset, a password change or a deactivation kept working for its 5 minutes.
 * Use AFTER `signed` (the signature proves the parameter was not edited). Arguments: the parameter naming the requester
 * (default `by`) and the refusal status: 403 (default), or 404 on the routes whose Phase 9 rule answers an unusable
 * signer "as unknown" (`EnsureSignedRequesterUsable::class.':by,404'`).
 */
final class EnsureSignedRequesterUsable
{
    /** The lifetime of every signed file link: the builders use it, so "issued = expires − LINK_MINUTES" never drifts. */
    public const int LINK_MINUTES = 5;

    /** The signed query parameter carrying the requester's password stamp. */
    public const string STAMP_PARAMETER = 'pw';

    /**
     * L-A3: a short keyed fingerprint (HMAC-SHA256 with the app key, 16 hex chars) of the user's CURRENT password hash.
     * Every link builder signs it into the URL; any password write changes the hash, so every older link dies at once,
     * whatever the clock says. The hash itself never leaves the server.
     */
    public static function passwordStamp(User $user): string
    {
        return substr(hash_hmac('sha256', 'signed-link|'.$user->id.'|'.$user->getAuthPassword(), config()->string('app.key')), 0, 16);
    }

    public function handle(Request $request, Closure $next, string $parameter = 'by', string $status = '403'): Response
    {
        $id = $request->query($parameter);
        $user = is_string($id) && $id !== '' ? User::query()->find($id) : null;

        if (! $user instanceof User || ! $user->is_active || $user->must_change_password
            || ! self::stampMatches($request, $user) || self::issuedBeforePasswordChange($request, $user)) {
            if ($status === '404') {
                throw new NotFoundHttpException;
            }

            return response()->json(['message' => __('files.signed_link_unusable'), 'code' => 'signed_link_unusable'], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }

    /** The link's password stamp equals the requester's current one (a link without a stamp is refused). */
    private static function stampMatches(Request $request, User $user): bool
    {
        $stamp = $request->query(self::STAMP_PARAMETER);

        return is_string($stamp) && hash_equals(self::passwordStamp($user), $stamp);
    }

    /** Defence in depth: a link issued before the requester's last password change or reset (issued = expires − LINK_MINUTES, whole seconds). */
    private static function issuedBeforePasswordChange(Request $request, User $user): bool
    {
        $changed = $user->getAttribute('password_changed_at');
        $expires = $request->query('expires');

        if ($changed === null || ! is_string($expires) || ! ctype_digit($expires)) {
            return false; // never changed; a signed link always carries `expires` (no expiry = not a temporary link)
        }

        $changedAt = $changed instanceof DateTimeInterface ? CarbonImmutable::instance($changed) : CarbonImmutable::parse((string) $changed);

        // `expires` has whole seconds, so a link issued in the same second as the change cannot be told apart: it opens.
        return CarbonImmutable::createFromTimestamp((int) $expires)->subMinutes(self::LINK_MINUTES)->lt($changedAt->startOfSecond());
    }
}
