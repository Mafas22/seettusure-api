<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\ChatConversation;
use App\Services\SeettuAIService;
use Exception;

class ChatbotController extends Controller
{
    public function chat(Request $request, $groupId, SeettuAIService $aiService)
    {
        try {
            $request->validate([
                'message' => 'required|string',
                'conversation_id' => 'nullable|integer'
            ]);

            $group = $request->user()->groups()
                ->with(['members', 'contributions', 'agreement'])
                ->findOrFail($groupId);

            // 1. Find or create the conversation
            if ($request->conversation_id) {
                $conversation = ChatConversation::where('user_id', $request->user()->id)
                    ->where('group_id', $group->id)
                    ->findOrFail($request->conversation_id);
            } else {
                $conversation = ChatConversation::create([
                    'user_id' => $request->user()->id,
                    'group_id' => $group->id,
                    'title' => substr($request->message, 0, 30) . '...'
                ]);
            }

            // 2. Get history
            $history = $conversation->messages->map(function($msg) {
                return ['role' => $msg->role, 'content' => $msg->content];
            })->toArray();

            // 3. Save user message to DB
            $conversation->messages()->create([
                'role' => 'user',
                'content' => $request->message
            ]);

            // 4. Generate AI response
            $reply = $aiService->generateResponse($group, $request->user(), $history, $request->message);

            // 5. Save AI response to DB
            $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $reply
            ]);

            return response()->json([
                'reply' => $reply,
                'conversation_id' => $conversation->id,
                'is_organizer' => $group->isOrganizedBy($request->user()->id),
            ]);

        } catch (Exception $e) {
            \Log::error('Seettu AI chat error: ' . $e->getMessage());
            return response()->json([
                'reply' => 'Sorry, Seettu AI is temporarily busy. Please try asking again in a moment.',
            ], 200);
        }
    }

    public function getHistory(Request $request, $groupId)
    {
        $conversations = ChatConversation::where('user_id', $request->user()->id)
            ->where('group_id', $groupId)
            ->with('messages')
            ->orderBy('updated_at', 'desc')
            ->get();

        return response()->json($conversations);
    }
}