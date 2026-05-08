<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Models\ChatbotLog;
use App\Models\Category;
use Illuminate\View\View;

class ChatbotController extends Controller
{
    protected $apiUrl;

    public function __construct()
    {
        $this->apiUrl = config('services.chatbot.api_url');
    }

    /**
     * Display chatbot prediction logs
     */
    public function logs(Request $request): View
    {
        $logs = ChatbotLog::with('user')->paginate(20);
        return view('chatbot.logs', compact('logs'));
    }

    /**
     * Predict category from user query
     */
    public function predict(Request $request)
    {
        $request->validate([
            'query' => 'required|string|min:10'
        ]);

        // Call Python API
        $response = Http::post($this->apiUrl . '/predict', [
            'text' => $request->query
        ]);

        if ($response->successful()) {
            $data = $response->json();

            // Log prediction for accuracy tracking
            ChatbotLog::create([
                'user_id' => auth()->id(),
                'user_query' => $request->query,
                'predicted_category_id' => $data['category_id'],
                'confidence_score' => $data['confidence_score']
            ]);

            return response()->json([
                'success' => true,
                'category' => $data
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'AI service unavailable'
        ], 503);
    }
}
