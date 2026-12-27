<?php

namespace Filament\Auth\Http\Controllers;

use Filament\Auth\Http\Requests\EmailVerificationRequest;
use Filament\Auth\Http\Responses\Contracts\EmailVerificationResponse;

class EmailVerificationController
{
    public function __invoke(EmailVerificationRequest $request): EmailVerificationResponse
    {
        $request->fulfill();

        return app(EmailVerificationResponse::class);
    }
}
