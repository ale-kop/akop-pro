<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreWaitlistEntryRequest;
use App\Models\WaitlistEntry;

class WaitlistController extends Controller
{
    public function store(StoreWaitlistEntryRequest $request)
    {
        WaitlistEntry::create($request->validated());

        return response()->json([
            'message' => 'Você entrou pra lista de espera! Avisaremos assim que o AKOP Pro abrir.',
            'type' => 'success',
        ]);
    }
}
