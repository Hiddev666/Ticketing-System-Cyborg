<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TicketController extends Controller
{
    /**
     * Menampilkan daftar semua ticket dengan filter
     *
     * GET /tickets
     */
    public function index(Request $request): View
    {
        $user = $request->user();

        $query = Ticket::query()
            ->with(['user', 'assignedTo', 'category'])
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            // Filter berdasarkan parameter
            ->when($request->filled('status'), fn($q) => $q->where('status', $request->status))
            ->when($request->filled('priority'), fn($q) => $q->where('priority', $request->priority))
            ->when($request->filled('category'), fn($q) => $q->where('category_id', $request->category))
            ->when($request->filled('assigned_to'), fn($q) => $q->where('assigned_to', $request->assigned_to))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->search;
                $q->where(function ($q) use ($search) {
                    $q->where('subject', 'like', "%{$search}%")
                        ->orWhere('ticket_number', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            });

        // Sorting
        $sortBy = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        $tickets = $query->paginate(10)->withQueryString();

        $categories = Category::all();
        $technicians = User::staff()->get();

        return view('tickets.index', compact(
            'tickets',
            'categories',
            'technicians'
        ));
    }

    /**
     * Menampilkan form pembuatan ticket baru
     *
     * GET /tickets/create
     */
    public function create(): View
    {
        $categories = Category::active()->get();

        return view('tickets.create', compact('categories'));
    }

    /**
     * Menyimpan ticket baru
     *
     * POST /tickets
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'category_id' => 'nullable|exists:ticket_categories,id',
            'subject' => 'required|string|max:255',
            'description' => 'required|string',
            'priority' => 'required|in:low,medium,high,urgent',
            'attachments' => 'nullable|array|max:5',
            'attachments.*' => 'file|mimes:pdf,doc,docx,jpg,jpeg,png|max:5120', // Max 5MB
        ]);

        $ticket = Ticket::create([
            'ticket_number' => Ticket::generateTicketNumber(),
            'user_id' => $request->user()->id,
            'category_id' => $validated['category_id'],
            'subject' => $validated['subject'],
            'description' => $validated['description'],
            'priority' => $validated['priority'],
            'status' => 'open',
        ]);

        // Handle attachments
        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                $path = $file->store("tickets/{$ticket->id}", 'public');
                $ticket->attachments()->create([
                    'file_path' => $path,
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => $file->getSize(),
                    'uploaded_by' => $request->user()->id,
                ]);
            }
        }

        // Auto-assign jika ada kategori dengan auto-assign enabled
        if ($ticket->category?->auto_assign) {
            $staff = $ticket->category->getAvailableStaff();
            if ($staff) {
                $ticket->update(['assigned_to' => $staff->id]);
                // Send notification to staff
                $staff->notify(new NewTicketAssignedNotification($ticket));
            }
        }

        return redirect()
            ->route('tickets.show', $ticket)
            ->with('success', 'Ticket berhasil dibuat dengan nomor: ' . $ticket->ticket_number);
    }

    /**
     * Menampilkan tiket milik user saat ini
     *
     * GET /tickets/my
     */
    public function my(Request $request): View
    {
        $user = $request->user();

        $tickets = Ticket::with(['user', 'assignedTo', 'category'])
            ->where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        $categories = Category::all();
        $technicians = User::staff()->get();

        return view('tickets.index', compact('tickets', 'categories', 'staffs'));
    }

    /**
     * Menampilkan tiket yang ditugaskan ke staff
     *
     * GET /tickets/assigned
     */
    public function assigned(Request $request): View
    {
        $user = $request->user();

        $tickets = Ticket::with(['user', 'assignedTo', 'category'])
            ->where('assigned_to', $user->id)
            ->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        $categories = TicketCategory::all();
        $staffs = User::staff()->get();

        return view('tickets.index', compact('tickets', 'categories', 'staffs'));
    }

    /**
     * Simpan pesan baru pada tiket
     *
     * POST /tickets/{ticket}/messages
     */
    public function storeMessage(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorize('view', $ticket);

        $validated = $request->validate([
            'message' => 'required|string',
        ]);

        $ticket->messages()->create([
            'user_id' => $request->user()->id,
            'message' => $validated['message'],
            'is_internal' => false,
        ]);

        return back()->with('success', 'Pesan berhasil dikirim.');
    }

    /**
     * Menampilkan detail ticket
     *
     * GET /tickets/{ticket}
     */
    public function show(Request $request, Ticket $ticket): View
    {
        $this->authorize('view', $ticket);

        $ticket->load(['user', 'assignedTo', 'category', 'messages.user']);

        // Filter internal messages for non-staff users
        if (!$request->user()->isStaff()) {
            $messages = $ticket->messages->reject(fn($m) => $m->is_internal);
            $ticket->setRelation('messages', $messages);
        }

        // Available staff untuk assignment
        $availableStaff = User::staff()->active()->get();

        return view('tickets.show', [
            'ticket' => $ticket,
            'availableStaff' => $availableStaff,
        ]);
    }

    /**
     * Menampilkan form edit ticket
     *
     * GET /tickets/{ticket}/edit
     */
    public function edit(Ticket $ticket): View
    {
        $this->authorize('update', $ticket);

        if (!$ticket->canBeEdited()) {
            return back()->with('error', 'Ticket tidak bisa diedit karena status: ' . $ticket->status);
        }

        $categories = TicketCategory::active()->get();

        return view('tickets.edit', compact('ticket', 'categories'));
    }

    /**
     * Update ticket
     *
     * PUT/PATCH /tickets/{ticket}
     */
    public function update(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorize('update', $ticket);

        $validated = $request->validate([
            'category_id' => 'nullable|exists:ticket_categories,id',
            'subject' => 'required|string|max:255',
            'description' => 'required|string',
            'priority' => 'required|in:low,medium,high,urgent',
        ]);

        $ticket->update($validated);

        return redirect()
            ->route('tickets.show', $ticket)
            ->with('success', 'Ticket berhasil diperbarui');
    }

    /**
     * Assign ticket ke staff
     *
     * POST /tickets/{ticket}/assign
     */
    public function assign(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorize('assign', $ticket);

        $validated = $request->validate([
            'assigned_to' => 'required|exists:users,id',
            'note' => 'nullable|string|max:500',
        ]);

        $staff = User::find($validated['assigned_to']);

        $ticket->update([
            'assigned_to' => $validated['assigned_to'],
            'assignment_note' => $validated['note'] ?? null,
            'assigned_at' => now(),
            'status' => 'in_progress',
        ]);

        // Add system comment dengan catatan lengkap
        $department = $staff->department ?? 'Staff';

        $commentContent = "🔧 Ticket assigned to **{$staff->name}** ({$department})";
        if (!empty($validated['note'])) {
            $commentContent .= "\n\n📝 **Note:** {$validated['note']}";
        }

        $ticket->comments()->create([
            'user_id' => $request->user()->id,
            'content' => $commentContent,
            'is_internal' => true,
        ]);

        // Notify assigned staff
        $staff->notify(new TicketAssignedNotification($ticket));

        return back()
            ->with('success', 'Ticket berhasil ditugaskan ke ' . $staff->name);
    }

    /**
     * Update status ticket
     *
     * POST /tickets/{ticket}/status
     */
    public function updateStatus(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorize('updateStatus', $ticket);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['open', 'in_progress', 'resolved', 'closed'])],
            'note' => 'nullable|string',
        ]);

        $status = $validated['status'];

        // Validasi perubahan status
        if ($status === 'closed' && !$ticket->canBeClosed()) {
            return back()
                ->with('error', 'Hanya ticket dengan status Resolved yang bisa di-close');
        }

        $updateData = ['status' => $status];

        if ($status === 'resolved') {
            $updateData['resolved_at'] = now();
        } elseif ($status === 'closed') {
            $updateData['closed_at'] = now();
        }

        $ticket->update($updateData);

        // Add status change comment
        $ticket->comments()->create([
            'user_id' => $request->user()->id,
            'content' => "Status changed to {$status}. " . ($validated['note'] ?? ''),
            'is_internal' => false,
        ]);

        // Notify ticket creator
        $ticket->user->notify(new TicketStatusChangedNotification($ticket, $status));

        return back()
            ->with('success', 'Status ticket berhasil diperbarui');
    }

    /**
     * Delete ticket
     *
     * DELETE /tickets/{ticket}
     */
    public function destroy(Ticket $ticket): RedirectResponse
    {
        $this->authorize('delete', $ticket);

        $ticket->delete();

        return redirect()
            ->route('tickets.index')
            ->with('success', 'Ticket berhasil dihapus');
    }

    /**
     * Get data untuk datatable (AJAX)
     *
     * GET /tickets/datatable
     */
    public function datatable(Request $request)
    {
        $user = $request->user();

        $query = Ticket::query()
            ->with(['user', 'assignedTo', 'category'])
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id));

        return datatables()->of($query)
            ->addColumn('action', function ($ticket) {
                return view('tickets.partials.actions', compact('ticket'))->render();
            })
            ->editColumn('created_at', function ($ticket) {
                return $ticket->created_at->format('d M Y H:i');
            })
            ->editColumn('status', function ($ticket) {
                return view('tickets.partials.status-badge', ['status' => $ticket->status])->render();
            })
            ->toJson();
    }

    /**
     * Assign multiple tickets to a technician
     *
     * POST /tickets/bulk/assign
     */
    public function bulkAssign(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ticket_ids' => 'required|string',
            'technician_id' => 'required|exists:users,id',
        ]);

        $ticketIds = array_map('intval', explode(',', trim($validated['ticket_ids'])));

        Ticket::whereIn('id', $ticketIds)
            ->update(['assigned_to' => $validated['technician_id']]);

        return back()
            ->with('success', 'Ticket berhasil ditugaskan ke teknisi');
    }

    /**
     * Update status of multiple tickets
     *
     * POST /tickets/bulk/status
     */
    public function bulkStatus(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ticket_ids' => 'required|string',
            'status' => ['required', Rule::in(['open', 'in_progress', 'resolved', 'closed'])],
        ]);

        $ticketIds = array_map('intval', explode(',', trim($validated['ticket_ids'])));
        $status = $validated['status'];

        $updateData = ['status' => $status];

        if ($status === 'resolved') {
            $updateData['resolved_at'] = now();
        } elseif ($status === 'closed') {
            $updateData['closed_at'] = now();
        }

        Ticket::whereIn('id', $ticketIds)
            ->update($updateData);

        return back()
            ->with('success', 'Status ticket berhasil diperbarui');
    }
}
