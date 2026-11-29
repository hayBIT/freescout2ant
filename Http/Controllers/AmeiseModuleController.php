<?php

namespace Modules\AmeiseModule\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\AmeiseModule\Services\TokenService;

class AmeiseModuleController extends Controller
{
    protected $tokenService;

    /**
     * Rücksprung der Ameise-Anmeldung.
     *
     * Der `code` wird nur eingelöst, wenn der mitgelieferte `state` zu dem
     * passt, den diese Session beim Start der Anmeldung erzeugt hat. Sonst
     * könnte ein Dritter einem Benutzer per Link seinen eigenen `code`
     * unterschieben — der Benutzer archivierte dann in die fremde Ameise.
     *
     * @return Response
     */
    public function auth(Request $request)
    {
        if ($request->has('code') || $request->has('error')) {
            // Einmal verwendbar: auch ein abgelehnter Rücksprung verbraucht ihn.
            $expected = $request->session()->pull(TokenService::STATE_SESSION_KEY);
            $state = $request->get('state');

            if (!is_string($expected) || $expected === '' || !is_string($state)
                || !hash_equals($expected, $state)
            ) {
                \Helper::log('token_generate', 'Ameise-Anmeldung abgewiesen: state fehlt oder passt nicht zur Session.');
                \Session::flash(
                    'flash_error_floating',
                    __('Die Verbindung mit der Ameise wurde abgebrochen, weil die Anmeldung nicht aus dieser Sitzung gestartet wurde. Bitte erneut über das Ameisen-Symbol verbinden.')
                );

                return $this->redirectBack();
            }

            if ($request->has('code')) {
                $this->tokenService = $this->tokenService ?? new TokenService($request->get('code'), auth()->user()->id);
                $this->tokenService->getAccessToken();
            }
        }

        return $this->redirectBack();
    }

    private function redirectBack()
    {
        if (session()->has('redirect_back')) {
            $url = session()->get('redirect_back');
            session()->forget('redirect_back');

            return redirect($url);
        }

        return redirect('/');
    }
}
