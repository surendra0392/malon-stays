<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class CustomerLogoutResponse implements LogoutResponseContract
{
    /**
     * Create an HTTP response that represents the customer logout outcome.
     *
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        $response = $request->wantsJson()
            ? new JsonResponse('', 204)
            : redirect(Fortify::redirects('logout', '/'));

        $response->headers->set('Clear-Site-Data', '"cache"');

        return $response;
    }
}
