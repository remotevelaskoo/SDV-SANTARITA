<?php

namespace App\Http\Controllers;

use App\Services\PreCadastro\LinkPublico;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Página para imprimir/compartilhar o link do pré-cadastro com QR code. */
class PreCadastroDivulgacaoController extends Controller
{
    public function __invoke(Request $request, LinkPublico $link): View
    {
        // ?para=moradores mostra o cartaz do link de moradores (PO, 15/12/2026).
        $publico = $request->query('para') === 'moradores' ? 'moradores' : 'visitantes';

        return view('pre-cadastro.divulgacao', [
            'publico' => $publico,
            'url' => $link->url($publico),
            'qr' => $link->qrSvg(publico: $publico),
        ]);
    }
}
