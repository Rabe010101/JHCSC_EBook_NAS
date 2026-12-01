<?php
/**
 * index.php — Unified Login Page (Students & Librarians)
 * Checks `librarians` first, then `students`.
 */
require_once __DIR__ . '/config/db.php';

// If already logged in, redirect to their respective dashboard
if (!empty($_SESSION['role'])) {
    if ($_SESSION['role'] === 'librarian') {
        header('Location: librarian/dashboard.php');
        exit;
    } elseif ($_SESSION['role'] === 'student') {
        header('Location: student/browse.php');
        exit;
    }
}

$error = '';
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';

    if ($identifier === '' || $password === '') {
        $error = 'Please enter your Student ID and password.';
    } else {
        // 1. Check `librarians` table first (admin login via School ID)
        $stmt = $pdo->prepare('SELECT * FROM librarians WHERE school_id = ? LIMIT 1');
        $stmt->execute([$identifier]);
        $librarian = $stmt->fetch();

        if ($librarian && password_verify($password, $librarian['password_hash'])) {
            if ($librarian['status'] !== 'active') {
                $error = 'This librarian account is currently inactive.';
            } else {
                session_regenerate_id(true);
                $libMid = trim((string) ($librarian['middle_name'] ?? ''));
                $_SESSION['role']         = 'librarian';
                $_SESSION['librarian_id'] = (int) $librarian['librarian_id'];
                $_SESSION['school_id']    = $librarian['school_id'];
                $_SESSION['first_name']   = $librarian['first_name'];
                $_SESSION['middle_name']  = $libMid;
                $_SESSION['last_name']    = $librarian['last_name'];
                $_SESSION['full_name']    = trim($librarian['first_name'] . ($libMid !== '' ? ' ' . $libMid : '') . ' ' . $librarian['last_name']);

                header('Location: librarian/dashboard.php');
                exit;
            }
        } else {
            // 2. Check `students` table strictly by Student ID (`school_id`)
            $stmt = $pdo->prepare('SELECT * FROM students WHERE school_id = ? LIMIT 1');
            $stmt->execute([$identifier]);
            $student = $stmt->fetch();

            if ($student && password_verify($password, $student['password_hash'])) {
                if ($student['status'] !== 'active') {
                    $error = 'Your student account is currently inactive. Please contact the Librarian.';
                } else {
                    session_regenerate_id(true);
                    $stuMid = trim((string) ($student['middle_name'] ?? ''));
                    $_SESSION['role']        = 'student';
                    $_SESSION['student_id']  = (int) $student['student_id'];
                    $_SESSION['school_id']   = $student['school_id'];
                    $_SESSION['first_name']  = $student['first_name'];
                    $_SESSION['middle_name'] = $stuMid;
                    $_SESSION['last_name']   = $student['last_name'];
                    $_SESSION['full_name']   = trim($student['first_name'] . ($stuMid !== '' ? ' ' . $stuMid : '') . ' ' . $student['last_name']);
                    $_SESSION['gender']      = $student['gender'] ?? '';
                    $_SESSION['campus']      = $student['campus'] ?? 'Pagadian Campus';
                    $_SESSION['course']      = $student['course'];
                    $_SESSION['year_level']  = (int) $student['year_level'];

                    header('Location: student/browse.php');
                    exit;
                }
            } else {
                $error = 'Invalid login credentials. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In — JHCSC E-Books</title>
    <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-32.png">
    <link rel="stylesheet" href="assets/css/style.css?v=34">
    <link rel="stylesheet" href="assets/css/toast.css?v=2">
    <script src="assets/js/toast.js?v=1" defer></script>
</head>
<body>
    <div class="hero-bg">
        <div class="hero-bg-layer layer-1"></div>
        <div class="hero-overlay"></div>
    </div>

    <div class="auth-wrapper">
        <div class="auth-card">
            <div class="auth-header">
                <img src="assets/images/logo.png" alt="JHCSC Library" class="auth-logo">
                <h1 class="auth-title">JHCSC E-BOOKS</h1>
                <p class="auth-subtitle">Sign in to access the digital library</p>
            </div>

            <?php if ($error !== ''): ?>
                <div class="alert alert-error" style="display:none;"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <form method="POST" action="index.php" autocomplete="on">
                <div class="form-group">
                    <label for="identifier">Student ID</label>
                    <input
                        type="text"
                        id="identifier"
                        name="identifier"
                        placeholder="e.g. 2023-00142"
                        autocomplete="username"
                        value="<?php echo htmlspecialchars($identifier); ?>"
                        required
                        autofocus
                    >
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="password-wrapper">
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            required
                        >
                        <button type="button" class="password-toggle" onclick="togglePassword('password', this)" aria-label="Show password" title="Show/Hide Password">
                            <svg class="icon-eye" viewBox="0 0 24 24">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                            </svg>
                            <svg class="icon-eye-off" viewBox="0 0 24 24" style="display:none;">
                                <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                <line x1="1" y1="1" x2="23" y2="23"></line>
                            </svg>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn-primary" style="margin-top: 0.4rem;">Sign In</button>
            </form>

            <div class="auth-footer">
                Don't have an account? <a href="register.php">Create an Account</a>
            </div>
        </div>
    </div>

    <script>
        function togglePassword(inputId, btn) {
            const input = document.getElementById(inputId);
            const eye = btn.querySelector('.icon-eye');
            const eyeOff = btn.querySelector('.icon-eye-off');
            if (input.type === 'password') {
                input.type = 'text';
                eye.style.display = 'none';
                eyeOff.style.display = 'block';
                btn.setAttribute('aria-label', 'Hide password');
            } else {
                input.type = 'password';
                eye.style.display = 'block';
                eyeOff.style.display = 'none';
                btn.setAttribute('aria-label', 'Show password');
            }
        }
    </script>
</body>
</html>
