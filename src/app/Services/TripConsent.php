<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TripConsent
{
    // One temporary grant per cohort membership and authenticated access token.
    // No bearer or grant is persisted in the browser outbox or evidence table.
    private static function key(Request $request): string
    {
        return hash_hmac('sha256', $request->bearerToken(), config('app.key'));
    }

    public static function issue($db, Request $request, string $tester): array
    {
        $binding = self::key($request);
        $grant = bin2hex(random_bytes(32));
        $expires = now()->addMinutes(30)->getTimestampMs();
        $db->table('consents')->updateOrInsert(compact('tester', 'binding'), [
            'digest' => hash('sha256', $grant), 'expires' => $expires,
        ]);

        return compact('tester', 'grant', 'expires') + ['backend' => config('diagnostics.revision')];
    }

    public static function requireActive($db, Request $request, string $tester): void
    {
        $grant = $request->header('X-Trip-Consent', '');
        abort_unless(is_string($grant) && strlen($grant) === 64 && $db->table('consents')
            ->where('tester', $tester)->where('binding', self::key($request))
            ->where('digest', hash('sha256', $grant))->where('expires', '>', now()->getTimestampMs())->exists(), 403);
    }

    public static function logout(Request $request): void
    {
        try {
            $tester = config('diagnostics.testers')[$request->user()->getKey()] ?? null;
            if ($tester) {
                DB::connection('diagnostics')->table('consents')->where('tester', $tester)->delete();
            }
        } catch (\Throwable) {
            // Diagnostics must never prevent logout. Grants also expire automatically.
        }
    }
}
