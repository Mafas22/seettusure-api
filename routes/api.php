<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AgreementController;
use App\Http\Controllers\AttestationController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\ContributionController;
use App\Http\Controllers\SettlementController;
use App\Http\Controllers\SimulationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\KeyController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\PenaltyController;
use App\Http\Controllers\EarlyExitController;
use App\Http\Controllers\PolicyEvaluationController;
use App\Http\Controllers\CalculationController;
use App\Http\Controllers\PaymentEvidenceController;
use App\Http\Controllers\DisputeController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ScheduledReportController;
use App\Http\Controllers\ReportExplainerController;

// Health check
Route::get('/v1/health', fn () => ['status' => 'ok']);

// Public Auth Routes (rate limited)
Route::post('/v1/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/v1/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/v1/password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/v1/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

// Protected Routes (Require Login + Global API Rate Limit)
Route::middleware(['auth:sanctum', 'throttle:120,1,api'])->group(function () {
    Route::get('/v1/user', function (Request $request) {
        return $request->user();
    });
    Route::post('/v1/logout', [AuthController::class, 'logout']);
    Route::put('/v1/profile', [AuthController::class, 'updateProfile']);
    Route::post('/v1/profile/password', [AuthController::class, 'changePassword'])->middleware('throttle:10,1');

    // Signing key registry
    Route::get('/v1/keys', [KeyController::class, 'index']);
    Route::post('/v1/keys', [KeyController::class, 'store']);

    // Group Routes
    Route::get('/v1/groups', [GroupController::class, 'index']);
    Route::post('/v1/groups', [GroupController::class, 'store']);
    Route::post('/v1/groups/join', [GroupController::class, 'join'])->middleware('throttle:20,1');
    Route::get('/v1/groups/{id}', [GroupController::class, 'show']);
    Route::put('/v1/groups/{id}', [GroupController::class, 'update']);
    Route::post('/v1/groups/{id}/members', [GroupController::class, 'addMember']);
    Route::patch('/v1/groups/{id}/members/{userId}', [GroupController::class, 'updateMemberStatus']);
    Route::delete('/v1/groups/{id}/members/{userId}', [GroupController::class, 'removeMember']);

    // Digital Seettu Agreement Routes
    Route::get('/v1/groups/{id}/agreements', [AgreementController::class, 'index']);
    Route::post('/v1/groups/{id}/agreements', [AgreementController::class, 'store']);
    Route::post('/v1/groups/{id}/agreements/{agreementId}/respond', [AgreementController::class, 'respond']);

    // Contribution / Ledger Routes
    Route::get('/v1/groups/{id}/contributions', [ContributionController::class, 'index']);
    Route::post('/v1/groups/{id}/contributions', [ContributionController::class, 'store']);
    Route::get('/v1/groups/{id}/ledger/verify', [LedgerController::class, 'verify']);
    Route::get('/v1/groups/{id}/ledger/export', [LedgerController::class, 'export']);
    Route::post('/v1/groups/{id}/ledger/checkpoints', [LedgerController::class, 'storeCheckpoint']);
    Route::post('/v1/groups/{id}/ledger/corrections', [LedgerController::class, 'storeCorrection']);
    Route::post('/v1/groups/{id}/ledger/verifications', [LedgerController::class, 'recordVerification']);

    // Pool Balance Attestation Routes
    Route::get('/v1/groups/{id}/attestations', [AttestationController::class, 'index']);
    Route::post('/v1/groups/{id}/attestations', [AttestationController::class, 'store']);

    // Late Payment & Penalty Management Routes
    Route::get('/v1/groups/{id}/penalties', [PenaltyController::class, 'index']);
    Route::post('/v1/groups/{id}/penalties/{penaltyId}/resolve', [PenaltyController::class, 'resolve']);

    // Early Exit & Walk-Out Settlement Routes
    Route::get('/v1/groups/{id}/early-exits', [EarlyExitController::class, 'index']);
    Route::post('/v1/groups/{id}/early-exits', [EarlyExitController::class, 'store']);
    Route::post('/v1/groups/{id}/early-exits/{exitId}/review', [EarlyExitController::class, 'review']);
    Route::post('/v1/groups/{id}/early-exits/{exitId}/cancel', [EarlyExitController::class, 'cancel']);
    Route::get('/v1/groups/{id}/early-exits/{exitId}/statement', [EarlyExitController::class, 'statementPdf']);

    // Settlement Policy Evaluation Engine (RC2)
    Route::get('/v1/groups/{id}/policy-evaluation', [PolicyEvaluationController::class, 'evaluate']);
    Route::get('/v1/groups/{id}/policy-evaluation/pdf', [PolicyEvaluationController::class, 'summaryPdf']);

    // Financial Calculation Engine & History
    Route::get('/v1/groups/{id}/calculations', [CalculationController::class, 'index']);
    Route::post('/v1/groups/{id}/calculations/snapshot', [CalculationController::class, 'saveSnapshot']);

    // Payment Evidence & Confirmation Routes
    Route::get('/v1/groups/{id}/payment-evidence', [PaymentEvidenceController::class, 'index']);
    Route::post('/v1/groups/{id}/payment-evidence', [PaymentEvidenceController::class, 'store']);
    Route::post('/v1/groups/{id}/payment-evidence/{evidenceId}/review', [PaymentEvidenceController::class, 'review']);
    Route::get('/v1/groups/{id}/payment-evidence/{evidenceId}/receipt', [PaymentEvidenceController::class, 'receipt']);

    // Dispute Management Routes
    Route::get('/v1/groups/{id}/disputes', [DisputeController::class, 'index']);
    Route::post('/v1/groups/{id}/disputes', [DisputeController::class, 'store']);
    Route::post('/v1/groups/{id}/disputes/{disputeId}/respond', [DisputeController::class, 'respond']);

    // Financial Dashboard Route
    Route::get('/v1/groups/{id}/dashboard', [DashboardController::class, 'show']);

    // Settlement & Simulation Routes
    Route::get('/v1/groups/{id}/settle', [SettlementController::class, 'calculate']);
    Route::post('/v1/groups/{id}/settle/snapshot', [SettlementController::class, 'saveSnapshot']);
    Route::get('/v1/groups/{id}/settle/history', [SettlementController::class, 'history']);
    Route::get('/v1/groups/{id}/settle/statement/{memberId}', [SettlementController::class, 'statementPdf']);
    Route::post('/v1/groups/{id}/simulate', [SimulationController::class, 'simulate']);
    Route::get('/v1/groups/{id}/simulate/compare', [SimulationController::class, 'compare']);
    Route::get('/v1/groups/{id}/simulate/pdf', [SimulationController::class, 'summaryPdf']);

    // PDF Report Routes
    Route::get('/v1/groups/{id}/report', [ReportController::class, 'generatePdf']);
    Route::get('/v1/groups/{id}/report/{type}', [ReportController::class, 'periodic'])
        ->where('type', 'daily|weekly|monthly');
    Route::get('/v1/groups/{id}/reports/{reportType}', [ReportController::class, 'customReport'])
        ->where('reportType', 'member-contributions|outstanding-payments|late-payments|penalties|payouts|settlements|agreement-completion');

    // Automated Weekly, Monthly, Daily & Custom Date-Range Reports
    Route::get('/v1/groups/{id}/automated-reports', [ScheduledReportController::class, 'index']);
    Route::post('/v1/groups/{id}/automated-reports/generate', [ScheduledReportController::class, 'generate']);
    Route::get('/v1/groups/{id}/automated-reports/pdf', [ScheduledReportController::class, 'pdf']);

    // AI Chatbot Routes (Dedicated AI rate limit bucket to protect quota)
    Route::post('/v1/groups/{id}/chat', [ChatbotController::class, 'chat'])->middleware('throttle:20,1,ai_chat');
    Route::get('/v1/groups/{id}/chat/history', [ChatbotController::class, 'getHistory']);

    // AI Financial Report Explainer (Feature 20 — Dedicated AI rate limit bucket)
    Route::post('/v1/groups/{id}/reports/explain', [ReportExplainerController::class, 'explain'])->middleware('throttle:15,1,ai_explain');

    // Notification Centre, Preferences & Payment Reminders Routes (Features 21–23)
    Route::get('/v1/notifications', [NotificationController::class, 'index']);
    Route::post('/v1/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::post('/v1/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::put('/v1/notifications/preferences', [NotificationController::class, 'updatePreferences']);
    Route::post('/v1/notifications/run-reminders', [NotificationController::class, 'runReminders']);
    Route::post('/v1/notifications/token', [NotificationController::class, 'updateToken']);
});