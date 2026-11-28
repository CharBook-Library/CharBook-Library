<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportTicketController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return SupportTicketResource::collection(
            $request->user()
                ->supportTickets()
                ->latest()
                ->paginate(20)
                ->withQueryString()
        )->response();
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:5', 'max:120'],
            'category' => ['required', 'in:'.implode(',', SupportTicket::CATEGORIES)],
            'description' => ['required', 'string', 'min:20', 'max:5000'],
        ]);

        $ticket = DB::transaction(fn () => $request->user()
            ->supportTickets()
            ->create([
                ...$data,
                'status' => SupportTicket::STATUS_OPEN,
            ]));

        return (new SupportTicketResource($ticket))
            ->response()
            ->setStatusCode(201);
    }
}
