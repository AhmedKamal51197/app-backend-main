<?php

namespace App\Traits;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\Response;

/**
 * A trait class defines the general api json responses
 */
trait ApiResponse
{
    /**
     * Generate successful json response
     */
    public function jsonSuccess(
        mixed $data,
        string $message = '',
        int $code = Response::HTTP_OK
    ): JsonResponse {
        $response = [
            'error' => false,
            // Messages are written in English; __() returns the Arabic text when the app is Arabic.
            'message' => $message === '' ? '' : __($message),
        ];

        // If it's a paginated result (either paginator or resource collection with pagination)
        if ($data instanceof LengthAwarePaginator || $data instanceof ResourceCollection && $data->resource instanceof LengthAwarePaginator) {
            $response['data'] = $data;
            $paginator = $data instanceof ResourceCollection ? $data->resource : $data;

            $response['meta'] = [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
            ];
        } else {
            $response['data'] = $data;
        }

        // Same as JSON_NUMERIC_CHECK (numeric strings become numbers), except for
        // text fields where digits must stay text: a phone "0501234567" would
        // otherwise lose its leading zero, a username "123" would become a number.
        $plain = json_decode(json_encode($response, JSON_UNESCAPED_SLASHES));

        return response()->json(self::numericCheck($plain), $code, [], JSON_UNESCAPED_SLASHES);
    }

    /** Keys whose values are always text, even when they look like a number. */
    private const TEXT_KEYS = [
        'mobile', 'phone', 'username', 'email', 'pending_email', 'otp',
        'iban', 'swift_code', 'account_number',
        'name', 'user_name', 'title', 'title_ar', 'title_en',
        'about', 'description', 'specialization', 'body', 'deletion_reason',
        'last_four', 'first_six',
    ];

    private static function numericCheck(mixed $value, int|string|null $key = null): mixed
    {
        if (is_array($value)) {
            foreach ($value as $k => $item) {
                $value[$k] = self::numericCheck($item, $k);
            }

            return $value;
        }

        // Objects stay objects (an empty {} must not turn into []).
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $k => $item) {
                $value->{$k} = self::numericCheck($item, $k);
            }

            return $value;
        }

        if (is_string($value) && is_numeric($value)
            && !(is_string($key) && in_array($key, self::TEXT_KEYS, true))) {
            return $value + 0;
        }

        return $value;
    }

    /**
     * Generate successful json response without convert string to numeric values
     */
    public function jsonSuccessWithStrings(mixed $data, string $message = '', int $code = Response::HTTP_OK): JsonResponse
    {
        return response()->json([
            'error' => false,
            'message' => $message,
            'data' => $data,
        ], $code, []);
    }

    /**
     * Failure json response that carries data (e.g. an error reason for the app).
     */
    public function jsonErrorWithData(?string $message, array $data, int $code = Response::HTTP_BAD_REQUEST): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => $message === null || $message === '' ? $message : __($message),
            'data' => $data,
        ], $code);
    }

    /**
     * * Generate failure json response
     */
    public function jsonError(?string $message, int $code = Response::HTTP_BAD_REQUEST, string $debug = ''): JsonResponse
    {
        $response = [
            'error' => true,
            'message' => $message === null || $message === '' ? $message : __($message),
            'data' => [],
        ];

        if (!app()->environment('production')) {
            $response['debug'] = $debug;
        }

        return response()->json($response, $code);
    }
}
