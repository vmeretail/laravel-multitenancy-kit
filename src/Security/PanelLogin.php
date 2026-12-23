<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Security;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;

final class PanelLogin extends Login
{
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();

        if ($response && filled($this->userUndertakingMultiFactorAuthentication)) {
            PanelSession::verify(Filament::auth()->user());
        } elseif ($response && Filament::auth()->user()->two_factor_reset_id) {
            session()->put('kit.reset.'.Filament::getAuthGuard(), Filament::auth()->user()->two_factor_reset_id);
        }

        return $response;
    }

    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->hidden()->dehydrated(false);
    }
}
