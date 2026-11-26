<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use EduPlay\Controllers\AdminController;
use EduPlay\Controllers\AnalyticsController;
use EduPlay\Controllers\AuthController;
use EduPlay\Controllers\GameController;
use EduPlay\Controllers\PublicController;
use EduPlay\Controllers\StudentController;
use EduPlay\Env;
use EduPlay\Response;
use EduPlay\Router;

$envCandidates = [
    dirname(__DIR__) . '/.env',
    dirname(__DIR__, 2) . '/.env',
];
foreach ($envCandidates as $envFile) {
    if (is_file($envFile)) {
        Env::load($envFile);
        break;
    }
}

set_exception_handler(static function (\Throwable $e): void {
    $debug = Env::bool('APP_DEBUG', false);
    $logDir = dirname(__DIR__) . '/storage/logs';
    if (is_dir($logDir)) {
        @file_put_contents(
            $logDir . '/error.log',
            sprintf("[%s] %s in %s:%d\n", gmdate('c'), $e->getMessage(), $e->getFile(), $e->getLine()),
            FILE_APPEND
        );
    }
    $msg = $debug ? $e->getMessage() : 'An internal server error occurred.';
    Response::error($msg, 500, 'INTERNAL_ERROR');
});

$router = new Router();

// Public routes
$router->get('/health', [PublicController::class, 'health']);
$router->get('/legal', [PublicController::class, 'legalDocuments']);
$router->get('/ngo-profile', [PublicController::class, 'ngoProfile']);
$router->get('/announcements', [PublicController::class, 'announcements']);
$router->get('/certificates/verify/{code}', [PublicController::class, 'verifyCertificate']);

// Auth & Account Management
$router->post('/auth/register', [AuthController::class, 'register']);
$router->post('/auth/verify-email', [AuthController::class, 'verifyEmail']);
$router->post('/auth/verify-guardian', [AuthController::class, 'verifyGuardianConsent']);
$router->post('/auth/login', [AuthController::class, 'login']);
$router->post('/auth/logout', [AuthController::class, 'logout']);
$router->get('/auth/me', [AuthController::class, 'me']);
$router->post('/auth/password-reset/request', [AuthController::class, 'requestPasswordReset']);
$router->post('/auth/password-reset/confirm', [AuthController::class, 'confirmPasswordReset']);
$router->post('/auth/consents', [AuthController::class, 'updateConsents']);
$router->post('/auth/delete-account', [AuthController::class, 'deleteAccount']);

// Student Dashboard & Profile
$router->get('/student/dashboard', [StudentController::class, 'dashboard']);
$router->get('/student/stages', [StudentController::class, 'stages']);
$router->get('/student/leaderboard', [StudentController::class, 'leaderboard']);
$router->get('/student/tokens', [StudentController::class, 'tokens']);
$router->post('/student/cosmetics/{id}/unlock', [StudentController::class, 'unlockCosmetic']);
$router->get('/student/incorrect-review', [StudentController::class, 'incorrectReview']);
$router->get('/student/notifications', [StudentController::class, 'notifications']);
$router->post('/student/notifications/{id}/read', [StudentController::class, 'markNotificationRead']);
$router->put('/student/profile', [StudentController::class, 'updateProfile']);
$router->post('/student/medal-address', [StudentController::class, 'submitMedalAddress']);
$router->get('/student/support-tickets', [StudentController::class, 'supportTickets']);
$router->post('/student/support-tickets', [StudentController::class, 'createSupportTicket']);
$router->post('/student/content-reports', [StudentController::class, 'reportContent']);

// Gameplay (Solo & Multiplayer)
$router->post('/game/solo/{stageId}/start', [GameController::class, 'startSolo']);
$router->post('/game/matches/{matchId}/answer', [GameController::class, 'submitAnswer']);
$router->post('/game/solo/{matchId}/finish', [GameController::class, 'finishSolo']);
$router->get('/game/rooms', [GameController::class, 'listRooms']);
$router->post('/game/rooms', [GameController::class, 'createRoom']);
$router->post('/game/rooms/join', [GameController::class, 'joinRoom']);
$router->post('/game/matchmake', [GameController::class, 'matchmake']);
$router->post('/game/rooms/{roomId}/ready', [GameController::class, 'toggleReady']);
$router->post('/game/rooms/{roomId}/start', [GameController::class, 'startRoomMatch']);
$router->get('/game/rooms/{roomId}/state', [GameController::class, 'roomState']);
$router->post('/game/matches/{matchId}/finish', [GameController::class, 'finishMatch']);

// Admin Console (RBAC + 2FA enforced)
$router->post('/admin/2fa/setup', [AdminController::class, 'setup2fa']);
$router->post('/admin/2fa/confirm', [AdminController::class, 'confirm2fa']);
$router->get('/admin/overview', [AdminController::class, 'overview']);
$router->get('/admin/students', [AdminController::class, 'students']);
$router->patch('/admin/students/{id}/status', [AdminController::class, 'updateStudentStatus']);
$router->get('/admin/roles', [AdminController::class, 'roles']);
$router->get('/admin/questions', [AdminController::class, 'questions']);
$router->post('/admin/questions', [AdminController::class, 'createQuestion']);
$router->patch('/admin/questions/{id}/review', [AdminController::class, 'reviewQuestion']);
$router->get('/admin/questions/export.csv', [AdminController::class, 'exportQuestionsCsv']);
$router->get('/admin/stages', [AdminController::class, 'stages']);
$router->put('/admin/stages/{id}', [AdminController::class, 'updateStage']);
$router->get('/admin/tokens/ledger', [AdminController::class, 'tokenLedger']);
$router->post('/admin/tokens/adjust', [AdminController::class, 'adjustTokens']);
$router->get('/admin/certificates', [AdminController::class, 'certificates']);
$router->post('/admin/certificates/{id}/decide', [AdminController::class, 'decideCertificate']);
$router->get('/admin/medals', [AdminController::class, 'medals']);
$router->patch('/admin/medals/{id}', [AdminController::class, 'updateMedal']);
$router->put('/admin/ngo-profile', [AdminController::class, 'updateNgoProfile']);
$router->get('/admin/support-tickets', [AdminController::class, 'supportTickets']);
$router->patch('/admin/support-tickets/{id}', [AdminController::class, 'replyTicket']);
$router->get('/admin/content-reports', [AdminController::class, 'contentReports']);
$router->get('/admin/audit-logs', [AdminController::class, 'auditLogs']);
$router->get('/admin/announcements', [AdminController::class, 'announcements']);
$router->post('/admin/announcements', [AdminController::class, 'createAnnouncement']);
$router->put('/admin/legal/{slug}', [AdminController::class, 'updateLegalDoc']);
$router->get('/admin/analytics', [AnalyticsController::class, 'summary']);

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $uriPath);
