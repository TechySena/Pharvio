<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Services\NotificationService;

final class NotificationController extends BaseController
{
    public function index(): void
    {
        requireAuth();

        $this->view('notifications.index', [
            'title'       => 'Notifications — ' . APP_NAME,
            'page'        => 'notifications',
            'pageTitle'   => 'Notifications',
            'breadcrumb'  => [['Dashboard', 'dashboard'], ['Notifications']],
            'notifications' => NotificationService::all(),
            'unreadCount' => NotificationService::unreadCount(),
        ]);
    }
}