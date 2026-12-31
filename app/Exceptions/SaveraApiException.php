<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Domain error with a stable machine code and an Arabic customer message.
 * Rendered as {error:{code,message_ar,details}} (spec §6).
 * Register in the host app's exception handler, or rely on render() here.
 */
class SaveraApiException extends Exception
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $messageAr,
        public readonly int $status = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($messageAr);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $this->errorCode,
                'message_ar' => $this->messageAr,
                'details' => $this->details,
            ],
        ], $this->status);
    }
}
