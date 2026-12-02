<?php
require_once __DIR__ . '/../../gameplay/bootstrap.php';
require_once __DIR__ . '/push.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

$currentUser = mlRequireAuthenticatedUser($pdo);
if (!mlIsAdminUserId($pdo, (int)$currentUser['UserID'])) {
    http_response_code(403);
    exit;
}

$dataMode = mlPushGetDataMode($pdo);
$token = $_POST['broadcast_csrf'] ?? null;
$sessionToken = $_SESSION['ml_push_broadcast_csrf'][$dataMode] ?? null;
$title = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
$body = is_string($_POST['body'] ?? null) ? trim($_POST['body']) : '';

if (!is_string($token) || !is_string($sessionToken) || $sessionToken === '' || !hash_equals($sessionToken, $token)) {
    $_SESSION['ml_admin_error'] = 'This send request expired or was already used. Review the notification before sending again.';
} elseif ($title === '' || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title, 'UTF-8') > 80
    || $body === '' || !mb_check_encoding($body, 'UTF-8') || mb_strlen($body, 'UTF-8') > 240) {
    $_SESSION['ml_admin_error'] = 'Enter a title of up to 80 characters and a message of up to 240 characters.';
} elseif (!mlPushServerReady($pdo)) {
    $_SESSION['ml_admin_error'] = 'Push sending is unavailable in this data mode.';
} else {
    $sendStarted = false;
    try {
        $subscriptions = mlPushLoadActiveSubscriptions($pdo);
        if ($subscriptions === []) {
            $_SESSION['ml_admin_error'] = 'There are no active push subscriptions in this data mode.';
        } else {
            $client = mlPushCreateWebPushClient();
            // Consume the form token while holding the session lock so the same post cannot send twice.
            unset($_SESSION['ml_push_broadcast_csrf'][$dataMode]);
            mlCloseSessionReadOnly();
            $sendStarted = true;

            // Give each device time to report a result even if the admin leaves the page.
            ignore_user_abort(true);
            if (function_exists('set_time_limit')) {
                set_time_limit(15 + 10 * count($subscriptions));
            }

            $payload = [
                'title' => $title,
                'body' => $body,
                'url' => mlUrl('season.php'),
                'tag' => 'musicball-broadcast-' . hash('sha256', $token),
            ];
            $sent = 0;
            foreach ($subscriptions as $subscription) {
                if (!mlPushEndpointHostAllowed($subscription['Endpoint'])) {
                    continue;
                }

                $delivery = mlPushSendNotification($client, $subscription, $payload);
                if ($delivery['success']) {
                    $sent++;
                }
                if ($delivery['expired']) {
                    try {
                        mlPushDisableSubscriptionById($pdo, (int)$subscription['PushSubscriptionID']);
                    } catch (Throwable $e) {
                        error_log('Could not disable an expired subscription after an admin push broadcast.');
                    }
                }
            }

            mlEnsureSessionWritable();
            $failed = count($subscriptions) - $sent;
            if ($sent > 0) {
                $_SESSION['ml_admin_message'] = 'Push service accepted the notification for ' . $sent . ($sent === 1 ? ' device.' : ' devices.');
            }
            if ($failed > 0) {
                $_SESSION['ml_admin_error'] = 'Sending failed for ' . $failed . ($failed === 1 ? ' device.' : ' devices.');
            }
        }
    } catch (Throwable $e) {
        error_log('Admin push broadcast could not finish.');
        mlEnsureSessionWritable();
        $_SESSION['ml_admin_error'] = $sendStarted
            ? 'The push broadcast did not finish. Some devices may have already received it.'
            : 'The push broadcast could not start.';
    }
}

header('Location: ' . mlUrl('admin.php?view=notification-status'), true, 303);
exit;
