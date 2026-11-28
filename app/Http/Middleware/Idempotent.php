<?php

namespace App\Http\Middleware;

use App\Domains\Shared\Models\IdempotencyKey;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\Support\ReadConnection;
use App\Http\Responses\ApiResponse;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class Idempotent
{
    public const string HEADER = 'Idempotency-Key';

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->headers->get(self::HEADER, ''));
        $user = $request->user();

        if ($key === '' || $user === null) {
            return $next($request);
        }

        if (mb_strlen($key) > IdempotencyKey::MAX_KEY_LENGTH) {
            return ApiResponse::error(ErrorCode::ValidationFailed, fields: ['Idempotency-Key' => ['max:'.IdempotencyKey::MAX_KEY_LENGTH]]);
        }

        $userId = (string) $user->getAuthIdentifier();
        $hash = self::hash($request);

        $stored = self::stored($userId, $key);

        if ($stored !== null) {
            return self::replay($stored, $hash);
        }

        $db = DB::connection(ReadConnection::primary());
        $db->beginTransaction();

        try {
            try {
                $row = new IdempotencyKey;
                $row->forceFill([
                    'id' => (string) Str::ulid(),
                    'user_id' => $userId,
                    'key' => $key,
                    'request_hash' => $hash,
                    'created_at' => now(),
                ])->save();
            } catch (UniqueConstraintViolationException) {
                $db->rollBack();

                $stored = self::stored($userId, $key);

                return $stored === null ? $next($request) : self::replay($stored, $hash);
            }

            $response = $next($request);

            if ($response->getStatusCode() >= 500) {
                $db->rollBack();

                return $response;
            }

            $row->forceFill([
                'response_status' => $response->getStatusCode(),
                'response_json' => (string) $response->getContent(),
            ])->save();

            $db->commit();

            return $response;
        } catch (Throwable $e) {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }

            throw $e;
        }
    }

    private static function stored(string $userId, string $key): ?IdempotencyKey
    {
        return IdempotencyKey::query()
            ->where('user_id', $userId)
            ->where('key', $key)
            ->whereNotNull('response_status')
            ->first();
    }

    private static function replay(IdempotencyKey $stored, string $hash): Response
    {
        if (! hash_equals($stored->request_hash, $hash)) {
            return ApiResponse::error(ErrorCode::IdempotencyKeyReused);
        }

        return response((string) $stored->response_json, (int) $stored->response_status, [
            'Content-Type' => 'application/json',
            'Idempotent-Replayed' => 'true',
        ]);
    }

    private static function hash(Request $request): string
    {
        $body = $request->all();
        self::sortRecursive($body);

        return hash('sha256', $request->method().'|'.$request->path().'|'.json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<mixed>  $value
     */
    private static function sortRecursive(array &$value): void
    {
        ksort($value);

        foreach ($value as &$item) {
            if (is_array($item)) {
                self::sortRecursive($item);
            }
        }
    }
}
