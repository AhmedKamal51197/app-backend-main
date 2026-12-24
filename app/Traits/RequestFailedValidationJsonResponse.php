<?php

namespace App\Traits;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A trait class defines the request failed validation json response
 */
trait RequestFailedValidationJsonResponse
{
    /**
     * Return fail validation response as json response
     */
    public function failedValidation(Validator $validator): mixed
    {
        // Custom messages() are written in English: show them in the app language.
        $errors = array_map(
            fn (array $messages) => array_map(fn ($message) => is_string($message) ? __($message) : $message, $messages),
            $validator->errors()->toArray()
        );
        $first = collect($errors)->flatten()->first();

        throw new HttpResponseException(
            response()->json([
                'error' => true,
                'message' => $first,
                // Every field with its messages, e.g. { "email": ["..."] }.
                'errors' => $errors,
            ], Response::HTTP_UNPROCESSABLE_ENTITY)
        );
    }
}
