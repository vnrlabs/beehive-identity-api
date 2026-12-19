<?php

declare(strict_types=1);

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use VnrLabs\Beehive\IdentityApi\Http\ApiPrincipal;
use VnrLabs\Beehive\IdentityApi\Http\ApiRoutes;
use VnrLabs\Beehive\IdentityApi\Http\LoginController;
use VnrLabs\Beehive\IdentityApi\Http\LogoutController;
use VnrLabs\Beehive\IdentityApi\Http\MeController;
use VnrLabs\Beehive\IdentityApi\Http\TokensController;

ApiRoutes::group(app(Router::class), static function (): void {
    Route::post('login', LoginController::class)->middleware('throttle:identity-api.login')->name('login');
    Route::get('me', MeController::class)->middleware([ApiPrincipal::class, 'throttle:identity-api.authenticated'])->name('me');
    Route::post('logout', LogoutController::class)->middleware([ApiPrincipal::class, 'throttle:identity-api.authenticated'])->name('logout');
    Route::post('tokens', [TokensController::class, 'store'])
        ->middleware([ApiPrincipal::class, 'throttle:identity-api.token_issue'])->name('tokens.issue');
    Route::middleware([ApiPrincipal::class, 'throttle:identity-api.authenticated'])->group(static function (): void {
        Route::get('tokens', [TokensController::class, 'index'])->name('tokens.index');
        Route::delete('tokens/{id}', [TokensController::class, 'destroy'])->name('tokens.revoke');
        Route::delete('tokens', [TokensController::class, 'destroyAll'])->name('tokens.revoke-all');
    });
});
