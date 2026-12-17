<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\User;
use App\Support\FamilyFileService;
use App\Support\SellerScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ficha da família (Fase 2 da área do vendedor), carregada sob demanda pela
 * gaveta lateral de Leads, Agendamentos, Visitas e do painel do vendedor.
 */
class FamilyFileController extends Controller
{
    public function __invoke(Request $request, Lead $lead, SellerScope $sellerScope, FamilyFileService $files): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $sellerScope->ensureCanAccessLead($user, $lead);

        return response()->json($files->build($lead, $user));
    }
}
