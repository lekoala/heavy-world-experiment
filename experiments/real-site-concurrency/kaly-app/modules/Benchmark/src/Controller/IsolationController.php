<?php

declare(strict_types=1);

namespace KalyBenchmark\Controller;

use Kaly\Core\AbstractController;
use Kaly\Core\HttpContext;
use Kaly\View\View;
use KalyBenchmark\Repository\IsolationRepository;
use Psr\Http\Message\ServerRequestInterface;

final class IsolationController extends AbstractController
{
    public function __construct(
        ServerRequestInterface $request,
        private readonly IsolationRepository $isolation,
    ) {
        parent::__construct($request);
    }

    public function isolate(string $token): View
    {
        $ctx = HttpContext::from($this->request);
        $principal = (object) ['name' => 'principal-' . $token];
        $permission = 'benchmark-' . $token;
        $ctx->auth()->authenticate($principal, [$permission]);
        $ctx->session()->set('owner', $token);

        return View::of('isolate', [
            'token' => $token,
            'routeAction' => $ctx->route()->action,
            'routeModule' => $ctx->route()->module,
            'locale' => $ctx->locale(),
            'authenticated' => $ctx->auth()->isAuthenticated(),
            'principalName' => $ctx->auth()->principal()->name,
            'permissionAllowed' => $ctx->auth()->allows($permission),
            'sessionOwner' => $ctx->session()->get('owner'),
            'requestId' => $ctx->requestId(),
            'transactionProbe' => $this->isolation->transactionBackendProbe(),
        ]);
    }
}
