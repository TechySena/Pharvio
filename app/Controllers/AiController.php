<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Services\AiAssistantService;
use Pharvio\Services\AuditLogService;

/**
 * AI Assistant (Phase 15).
 *
 * Renders the assistant workspace and handles the (server-side) chat API.
 * The OpenAI API key never touches JavaScript; the browser only exchanges
 * plain-text questions and answers with this controller.
 *
 * Permissions:
 *   use-ai-assistant → view the page and send questions.
 */
final class AiController extends BaseController
{
    public function index(): void
    {
        requirePermission('use-ai-assistant');

        $service = new AiAssistantService();

        $this->view('ai.index', [
            'title'      => 'AI Assistant — ' . APP_NAME,
            'page'       => 'ai',
            'pageTitle'  => 'AI Assistant',
            'configured' => $service->isConfigured(),
            'model'      => $service->configuredModel(),
            'extraJs'    => '<script src="' . e(asset_url('js/ai.js')) . '"></script>',
        ]);
    }

    /**
     * Chat endpoint (JSON). Validates CSRF, defers to the server-side
     * service, and always returns the { success, message, ... } shape.
     */
    public function assist(): void
    {
        requirePermission('use-ai-assistant');

        // CSRF check via header (sent by Pharvio.fetch) or POST field.
        $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? ''));
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            response()->json(['success' => false, 'message' => 'Invalid or expired security token.'], 403);
        }

        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            response()->json(['success' => false, 'message' => 'Invalid request body.'], 400);
        }

        $message = trim((string) ($data['message'] ?? ''));

        // Keep a short, safe trace in the audit log (never the API key).
        AuditLogService::log(
            'ai_query',
            'ai',
            null,
            'AI assistant question: ' . mb_substr($message, 0, 150)
        );

        $result = (new AiAssistantService())->ask($message);

        if ($result['ok']) {
            response()->json([
                'success' => true,
                'message' => 'Reply generated.',
                'reply'   => $result['reply'] ?? '',
            ]);
        }

        response()->json(['success' => false, 'message' => $result['message']], 422);
    }
}