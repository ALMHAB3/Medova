<?php

namespace App\Modules\Shared\Http;

use App\Modules\Shared\ApiError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Turns every exception into {"error":{"code","message"}}. Only ApiError's own message is ever shown. */
final class ErrorResponse
{
    private const ERRORS = [
        400 => ['bad_request', 'الطلب غير صحيح.'],
        401 => ['unauthenticated', 'سجّل الدخول أولًا.'],
        403 => ['forbidden', 'لا تملك صلاحية لهذا الإجراء.'],
        404 => ['not_found', 'العنصر المطلوب غير موجود.'],
        405 => ['method_not_allowed', 'طريقة الطلب غير مسموحة.'],
        413 => ['payload_too_large', 'حجم الطلب أكبر من المسموح.'],
        422 => ['validation_failed', 'تحقق من البيانات المدخلة.'],
        429 => ['too_many_requests', 'محاولات كثيرة. انتظر قليلًا ثم حاول مرة أخرى.'],
        500 => ['server_error', 'حدث خطأ غير متوقع. حاول مرة أخرى لاحقًا.'],
        503 => ['unavailable', 'الخدمة غير متاحة الآن. حاول مرة أخرى لاحقًا.'],
    ];

    public static function from(Throwable $e): ?JsonResponse
    {
        if ($e instanceof HttpResponseException) {
            return null; // It already carries its response.
        }

        if ($e instanceof ApiError) {
            return self::json($e->status, ['code' => $e->errorCode, 'message' => $e->getMessage()]);
        }

        $status = match (true) {
            $e instanceof ValidationException => 422,
            $e instanceof AuthenticationException => 401,
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            self::tookTooLong($e) => 503,
            default => 500,
        };

        [$code, $message] = self::ERRORS[$status] ?? self::ERRORS[$status < 500 ? 400 : 500];
        $error = ['code' => $code, 'message' => $message];

        if ($e instanceof ValidationException) {
            $error['fields'] = $e->errors();
        }

        return self::json($status, $error, $e instanceof HttpExceptionInterface ? $e->getHeaders() : []);
    }

    /** A limit of config/database.php, a deadlock, or a connection that such a limit has closed. Nothing was saved. */
    private static function tookTooLong(Throwable $e): bool
    {
        for (; $e; $e = $e->getPrevious()) {
            if ($e instanceof PDOException && (in_array($e->getCode(), ['57014', '55P03', '40P01', '25P03', '25P04'], true) || app(LostConnectionDetector::class)->causedByLostConnection($e))) {
                return true;
            }
        }

        return false;
    }

    private static function json(int $status, array $error, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => $error], $status, $headers, JSON_UNESCAPED_UNICODE);
    }
}
