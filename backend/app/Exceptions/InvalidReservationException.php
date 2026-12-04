<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvalidReservationException extends Exception
{

// قام بإنشاء خاصية في الكلاس اسمها: protected string $errorCode.
// استقبل القيمة القادمة من الخارج عند استدعاء الكلاس.
// قام بربطها وإسنادها تلقائياً: $this->errorCode = $errorCode.

// PHP 8: Constructor Property Promotion
// instead of: 1-declare variable, 2-recieve var info from constructor, 3-assign a value to it
// you can use any access propoerty (public, private, protected) inside constructor & make it shorter for your self
    public function __construct(
        string $message = 'The requested reservation cannot be converted into an order.',
        protected string $errorCode = 'INVALID_RESERVATION',
        int $statusCode = 422
    ) {
        parent::__construct($message, $statusCode);
    }


    /* 
    هنا يأتي سحر ميزة في Laravel تُسمى: Renderable Exceptions.

عندما تضع داخل كلاس الاستثناء دالة اسمها render(Request $request):

أنت تقول لـ Laravel: "إذا انفجر هذا الاستثناء في أي مكان داخل التطبيق، لا تعطل السيرفر ولا تُعد خطأ 500! بل خذ هذه الدالة وحوّل هذا الاستثناء تلقائياً إلى رد JSON منسق وأنيق للعميل."
*/
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error_code' => $this->errorCode,
            'message' => $this->getMessage(),
        ], $this->getCode() ?: 422);
    }
}
