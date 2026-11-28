<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportTicketController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:open,in_review,resolved,all'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $status = $filters['status'] ?? SupportTicket::STATUS_OPEN;

        $query = SupportTicket::query()
            ->with(['user:id,name,username', 'resolver:id,name']);

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if ($status === SupportTicket::STATUS_OPEN) {
            $query->oldest();
        } else {
            $query->latest();
        }

        return SupportTicketResource::collection(
            $query->paginate($filters['per_page'] ?? 30)->withQueryString()
        )->response();
    }

    public function update(Request $request, SupportTicket $supportTicket): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', SupportTicket::STATUSES)],
            'staff_response' => [
                'required_if:status,'.SupportTicket::STATUS_RESOLVED,
                'nullable',
                'string',
                'min:5',
                'max:2000',
            ],
        ]);

        $isResolved = $data['status'] === SupportTicket::STATUS_RESOLVED;
        $updates = [
            'status' => $data['status'],
            'resolved_by_id' => $isResolved ? $request->user()->id : null,
            'resolved_at' => $isResolved ? now() : null,
            'staff_response' => $isResolved ? $data['staff_response'] : null,
        ];

        $supportTicket->update($updates);
        $supportTicket->load(['user:id,name,username', 'resolver:id,name']);

        return (new SupportTicketResource($supportTicket))->response();
    }
}
