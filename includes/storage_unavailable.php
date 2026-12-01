<?php
/**
 * includes/storage_unavailable.php
 * Rendered with HTTP 503 when the website is temporarily unavailable.
 */

if (!headers_sent()) {
    http_response_code(503);
    header('Retry-After: 15');
}

// Handle AJAX / JSON requests gracefully
$isAjax = (
    (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
    (!empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
);

if ($isAjax) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'ok'      => false,
        'offline' => true,
        'message' => 'The website is temporarily unavailable. Please try again shortly.'
    ]);
    exit;
}

// Compute base URL dynamically so assets resolve whether accessed from `/`, `/student/*`, or `/librarian/*`
$projectRoot = str_replace('\\', '/', realpath(__DIR__ . '/..') ?: dirname(__DIR__));
$docRoot     = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '');
$appBaseUrl  = '';
if ($docRoot !== '' && stripos($projectRoot, $docRoot) === 0) {
    $appBaseUrl = rtrim(substr($projectRoot, strlen($docRoot)), '/');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Website Temporarily Unavailable — JHCSC E-Books</title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars($appBaseUrl) ?>/assets/icons/favicon-32.png">
    <link rel="stylesheet" href="<?= htmlspecialchars($appBaseUrl) ?>/assets/css/style.css?v=7">
    <style>
        .unavailable-emoji-box {
            width: 64px;
            height: 64px;
            margin: 0 auto 1.15rem;
            border-radius: 50%;
            background: #F1F5F9;
            border: 1px solid #E2E8F0;
            color: #64748B;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .unavailable-heading {
            font-size: 1.25rem;
            font-weight: 800;
            color: #0F172A;
            margin-bottom: 0.55rem;
            text-align: center;
        }
        .unavailable-message {
            font-size: 0.9rem;
            color: #64748B;
            line-height: 1.6;
            text-align: center;
            margin-bottom: 1.6rem;
        }
        .btn-retry {
            width: 100%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.8rem 1.25rem;
            border: none;
            border-radius: 10px;
            background: var(--primary);
            color: #FFFFFF;
            font-size: 0.92rem;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.2s ease, transform 0.15s ease;
            box-shadow: 0 4px 12px rgba(16, 138, 67, 0.25);
        }
        .btn-retry:hover {
            background: var(--primary-hover);
        }
        .btn-retry:active {
            transform: translateY(1px);
        }
        .btn-retry:disabled {
            opacity: 0.75;
            cursor: wait;
        }
        @keyframes spinRetry {
            to { transform: rotate(360deg); }
        }
        .spin {
            animation: spinRetry 0.8s linear infinite;
        }
    </style>
</head>
<body>
    <div class="hero-bg">
        <div class="hero-bg-layer layer-1"></div>
        <div class="hero-overlay"></div>
    </div>

    <div class="auth-wrapper">
        <div class="auth-card" style="text-align: center;">
            <div class="auth-header" style="margin-bottom: 1.25rem;">
                <img src="<?= htmlspecialchars($appBaseUrl) ?>/assets/images/logo.png" alt="JHCSC Library" class="auth-logo">
                <h1 class="auth-title">JHCSC E-BOOKS</h1>
            </div>

            <div class="unavailable-emoji-box" aria-hidden="true">
                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"></circle>
                    <path d="M16 16s-1.5-2-4-2-4 2-4 2"></path>
                    <line x1="9" y1="9" x2="9.01" y2="9"></line>
                    <line x1="15" y1="9" x2="15.01" y2="9"></line>
                </svg>
            </div>

            <h2 class="unavailable-heading">Website Temporarily Unavailable</h2>
            <p class="unavailable-message">
                We're sorry, the website cannot be reached right now and may be undergoing maintenance or experiencing a temporary service interruption. Please try refreshing the page in a few moments.
            </p>

            <button type="button" class="btn-retry" id="retryBtn" onclick="retryPage(this)">
                <svg id="retryIcon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="23 4 23 10 17 10"></polyline>
                    <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path>
                </svg>
                <span id="retryLabel">Try Again</span>
            </button>
        </div>
    </div>

    <script>
        function retryPage(btn) {
            btn.disabled = true;
            document.getElementById('retryIcon').classList.add('spin');
            document.getElementById('retryLabel').textContent = 'Refreshing...';
            window.location.reload();
        }
    </script>
</body>
</html>
<?php
exit;
