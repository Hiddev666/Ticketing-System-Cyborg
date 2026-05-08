<?php

namespace App\Http\Controllers;

use App\Models\KnowledgeBase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;

class KnowledgeBaseController extends Controller
{
    public function index(): View
    {
        $knowledgeBase = KnowledgeBase::with('category')->paginate(10);
        return view('knowledge.index', compact('knowledgeBase'));
    }

    public function exportDataset()
    {
        // Get all knowledge base data with categories
        $data = DB::table('knowledge_bases')
            ->join(
                'categories',
                'knowledge_bases.category_id',
                '=',
                'categories.id'
            )
            ->select(
                'knowledge_bases.original_text',
                'categories.name as category_name'
            )
            ->get();

        if ($data->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No training data available'
            ], 404);
        }

        // Create CSV file
        $csvPath = storage_path('app/dataset.csv');
        $handle = fopen($csvPath, 'w');

        // Write header
        fputcsv($handle, ['original_text', 'category_name']);

        // Write data rows
        foreach ($data as $row) {
            fputcsv($handle, [
                $row->original_text,
                $row->category_name
            ]);
        }

        fclose($handle);

        // Send to Python API
        $response = Http::attach(
            'file',
            file_get_contents($csvPath),
            'dataset.csv'
        )->post(config('services.chatbot.api_url') . '/train');

        if ($response->successful()) {
            return response()->json([
                'success' => true,
                'accuracy' => $response->json('accuracy'),
                'message' => 'Model trained successfully!'
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Training failed'
        ], 500);
    }
}
