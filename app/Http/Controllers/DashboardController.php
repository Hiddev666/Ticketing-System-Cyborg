<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Menampilkan dashboard dengan statistik ticket
     *
     * GET /dashboard
     */
    public function index(Request $request): View
    {
        $user = $request->user();

        // Statistik dasar
        $stats = [
            'total' => $this->getTicketCount($user, 'all'),
            'open' => $this->getTicketCount($user, 'open'),
            'in_progress' => $this->getTicketCount($user, 'in_progress'),
            'resolved' => $this->getTicketCount($user, 'resolved'),
            'closed' => $this->getTicketCount($user, 'closed'),
        ];

        // Ticket by priority
        $priorityStats = Ticket::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->selectRaw('priority, COUNT(*) as count')
            ->groupBy('priority')
            ->pluck('count', 'priority')
            ->toArray();

        // Recent tickets
        $recentTickets = Ticket::query()
            ->with(['user', 'assignedTo'])
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        // Tickets by category (chart data)
        $categoryStats = Ticket::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->selectRaw('category_id, COUNT(*) as count')
            ->with('category')
            ->groupBy('category_id')
            ->get();

        $highPriorityCount = $priorityStats['high'] ?? 0;
        $mediumPriorityCount = $priorityStats['medium'] ?? 0;
        $lowPriorityCount = $priorityStats['low'] ?? 0;
        $priorityTotal = $highPriorityCount + $mediumPriorityCount + $lowPriorityCount;

        $highPriorityPercentage = $priorityTotal ? round($highPriorityCount / $priorityTotal * 100) : 0;
        $mediumPriorityPercentage = $priorityTotal ? round($mediumPriorityCount / $priorityTotal * 100) : 0;
        $lowPriorityPercentage = $priorityTotal ? round($lowPriorityCount / $priorityTotal * 100) : 0;

        $slaMetCount = Ticket::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->whereNotNull('sla_due_date')
            ->whereNotNull('resolved_at')
            ->whereColumn('resolved_at', '<=', 'sla_due_date')
            ->count();

        $slaTotalCount = Ticket::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->whereNotNull('sla_due_date')
            ->whereNotNull('resolved_at')
            ->count();

        $slaCompliance = $slaTotalCount ? round($slaMetCount / $slaTotalCount * 100) : 100;

        $chatbotLogQuery = \App\Models\ChatbotLog::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id));

        $totalQueries = $chatbotLogQuery->count();
        $correctPredictions = clone $chatbotLogQuery;
        $correctPredictions = $correctPredictions->where('is_correct', true)->count();
        $avgConfidenceQuery = clone $chatbotLogQuery;
        $avgConfidence = round($avgConfidenceQuery->avg('confidence_score') ?: 0);
        $chatbotAccuracy = $totalQueries ? round($correctPredictions / $totalQueries * 100) : 0;
        $modelAccuracy = $chatbotAccuracy;

        $trainingDataCount = \App\Models\KnowledgeBase::count();
        $lastTrainedAt = '-';

        $start = now()->subMonths(5)->startOfMonth();
        $months = collect();
        for ($i = 0; $i < 6; $i++) {
            $months->push($start->copy()->addMonths($i)->format('M Y'));
        }

        $createdCounts = Ticket::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->selectRaw('DATE_FORMAT(created_at, "%b %Y") as month, COUNT(*) as count')
            ->where('created_at', '>=', $start)
            ->groupBy('month')
            ->pluck('count', 'month');

        $resolvedCounts = Ticket::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->selectRaw('DATE_FORMAT(resolved_at, "%b %Y") as month, COUNT(*) as count')
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', $start)
            ->groupBy('month')
            ->pluck('count', 'month');

        $lateCounts = Ticket::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->selectRaw('DATE_FORMAT(resolved_at, "%b %Y") as month, COUNT(*) as count')
            ->whereNotNull('resolved_at')
            ->whereNotNull('sla_due_date')
            ->whereColumn('resolved_at', '>', 'sla_due_date')
            ->where('resolved_at', '>=', $start)
            ->groupBy('month')
            ->pluck('count', 'month');

        $monthlyCreated = [];
        $monthlyResolved = [];
        $monthlyLate = [];
        foreach ($months as $month) {
            $monthlyCreated[] = $createdCounts->get($month, 0);
            $monthlyResolved[] = $resolvedCounts->get($month, 0);
            $monthlyLate[] = $lateCounts->get($month, 0);
        }

        $categoryLabels = $categoryStats->map(fn($row) => $row->category->name ?? 'Uncategorized')->toArray();
        $categoryData = $categoryStats->pluck('count')->toArray();

        // Tickets assigned to me (untuk staff)
        $myAssignedTickets = [];
        if ($user->isStaff()) {
            $myAssignedTickets = Ticket::query()
                ->where('assigned_to', $user->id)
                ->whereIn('status', ['open', 'in_progress'])
                ->orderBy('priority', 'desc')
                ->limit(5)
                ->get();
        }

        // Monthly trend (last 6 months)
        $monthlyTrend = Ticket::query()
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->selectRaw('DATE_FORMAT(created_at, "%Y-%m") as month, COUNT(*) as count')
            ->where('created_at', '>=', now()->subMonths(6))
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        return view('dashboard', compact(
            'stats',
            'priorityStats',
            'highPriorityCount',
            'mediumPriorityCount',
            'lowPriorityCount',
            'highPriorityPercentage',
            'mediumPriorityPercentage',
            'lowPriorityPercentage',
            'slaCompliance',
            'recentTickets',
            'categoryStats',
            'categoryLabels',
            'categoryData',
            'myAssignedTickets',
            'monthlyTrend',
            'months',
            'monthlyCreated',
            'monthlyResolved',
            'monthlyLate',
            'totalQueries',
            'correctPredictions',
            'avgConfidence',
            'chatbotAccuracy',
            'modelAccuracy',
            'trainingDataCount',
            'lastTrainedAt'
        ));
    }

    /**
     * Helper untuk menghitung jumlah ticket berdasarkan status
     */
    private function getTicketCount($user, string $status): int
    {
        return Ticket::query()
            ->when($status !== 'all', fn($q) => $q->where('status', $status))
            ->when(!$user->isAdmin(), fn($q) => $q->where('user_id', $user->id))
            ->count();
    }
}
