<?php
/**
 * register.php — 3-Step Mobile-Friendly Account Registration
 * Step 1: Personal Info (`first_name`, `middle_name`, `last_name`, `gender`)
 * Step 2: School Info (`campus`, `course`, `year_level`)
 * Step 3: Account Login (`school_id`, `password_hash`)
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/campus_courses.php';

if (!empty($_SESSION['role'])) {
    header('Location: ' . ($_SESSION['role'] === 'librarian' ? 'librarian/dashboard.php' : 'student/browse.php'));
    exit;
}

$campusCoursesMap = getJhcscCampusCoursesMap();
$campuses         = array_keys($campusCoursesMap);
$error            = '';
$initialStep      = 1;

// Form sticky values
$school_id   = '';
$first_name  = '';
$middle_name = '';
$last_name   = '';
$gender      = '';
$campus      = '';
$course      = '';
$year_level  = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $school_id        = trim($_POST['school_id'] ?? '');
    $first_name       = trim($_POST['first_name'] ?? '');
    $raw_middle       = trim(rtrim(trim($_POST['middle_name'] ?? ''), '.'));
    $middle_name      = $raw_middle !== '' ? (mb_strtoupper($raw_middle, 'UTF-8') . '.') : '';
    $last_name        = trim($_POST['last_name'] ?? '');
    $gender           = trim($_POST['gender'] ?? '');
    $campus           = trim($_POST['campus'] ?? '');
    $course           = trim($_POST['course'] ?? '');
    $year_level       = (int) ($_POST['year_level'] ?? 0);
    $password         = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    $allowedCoursesForCampus = isset($campusCoursesMap[$campus]) ? array_keys($campusCoursesMap[$campus]) : [];
    $maxYearForCourse        = getProgramMaxYearLevel($course);

    // Step 1 validation: Personal Info
    if ($first_name === '' || $last_name === '') {
        $error       = 'Please enter your first and last name.';
        $initialStep = 1;
    } elseif ($raw_middle !== '' && !preg_match('/^[a-zA-ZÑñ]$/u', $raw_middle)) {
        $error       = 'Middle initial must be a single letter.';
        $initialStep = 1;
    } elseif (!in_array($gender, ['Male', 'Female'], true)) {
        $error       = 'Please select your gender.';
        $initialStep = 1;
    }
    // Step 2 validation: School Info
    elseif (!in_array($campus, $campuses, true)) {
        $error       = 'Please select your campus.';
        $initialStep = 2;
    } elseif (!in_array($course, $allowedCoursesForCampus, true)) {
        $error       = 'Please select a valid course for the chosen campus.';
        $initialStep = 2;
    } elseif ($year_level < 1 || $year_level > $maxYearForCourse) {
        $error       = 'Please select a valid year level (1 to ' . $maxYearForCourse . ').';
        $initialStep = 2;
    }
    // Step 3 validation: Account Login
    elseif ($school_id === '') {
        $error       = 'Please enter your Student ID.';
        $initialStep = 3;
    } elseif (strlen($password) < 6) {
        $error       = 'Password must be at least 6 characters long.';
        $initialStep = 3;
    } elseif ($password !== $confirm_password) {
        $error       = 'Passwords do not match.';
        $initialStep = 3;
    } else {
        // Check if school_id is already taken across students and librarians
        $stmtId = $pdo->prepare('SELECT student_id FROM students WHERE school_id = ? LIMIT 1');
        $stmtId->execute([$school_id]);
        $stmtLibId = $pdo->prepare('SELECT librarian_id FROM librarians WHERE school_id = ? LIMIT 1');
        $stmtLibId->execute([$school_id]);

        if ($stmtId->fetch() || $stmtLibId->fetch()) {
            $error       = 'That School ID is already registered.';
            $initialStep = 3;
        } else {
            $password_hash = password_hash($password, PASSWORD_DEFAULT);
            $middle_db     = ($middle_name === '') ? null : $middle_name;

            $insert = $pdo->prepare('
                INSERT INTO students
                    (school_id, first_name, middle_name, last_name, gender, campus, course, year_level, password_hash, status)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, "active")
            ');
            $insert->execute([
                $school_id,
                $first_name,
                $middle_db,
                $last_name,
                $gender,
                $campus,
                $course,
                $year_level,
                $password_hash
            ]);

            $newStudentId = (int) $pdo->lastInsertId();

            // Log the newly registered user in right away
            session_regenerate_id(true);
            $_SESSION['role']        = 'student';
            $_SESSION['student_id']  = $newStudentId;
            $_SESSION['school_id']   = $school_id;
            $_SESSION['first_name']  = $first_name;
            $_SESSION['middle_name'] = $middle_name;
            $_SESSION['last_name']   = $last_name;
            $_SESSION['full_name']   = trim($first_name . ($middle_name !== '' ? ' ' . $middle_name : '') . ' ' . $last_name);
            $_SESSION['gender']      = $gender;
            $_SESSION['campus']      = $campus;
            $_SESSION['course']      = $course;
            $_SESSION['year_level']  = $year_level;

            header('Location: student/browse.php');
            exit;
        }
    }
}

$hasCampusSelected = ($campus !== '' && isset($campusCoursesMap[$campus]));
$initialCourses    = $hasCampusSelected ? $campusCoursesMap[$campus] : [];
$hasCourseSelected = ($hasCampusSelected && $course !== '' && isset($initialCourses[$course]));
$initialMaxYear    = $hasCourseSelected ? getProgramMaxYearLevel($course) : 4;
$mastersCodes      = getMastersCourseCodes();

$stepSubtitles = [
    1 => 'Step 1 of 3 — Enter your personal details',
    2 => 'Step 2 of 3 — Select your campus and program',
    3 => 'Step 3 of 3 — Set up your Student ID and password',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create an Account — JHCSC E-Books</title>
    <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-32.png">
    <link rel="stylesheet" href="assets/css/style.css?v=51">
    <link rel="stylesheet" href="assets/css/toast.css?v=2">
    <script src="assets/js/toast.js?v=1" defer></script>
    <script src="assets/js/custom-select.js?v=2" defer></script>
</head>
<body>
    <div class="hero-bg">
        <div class="hero-bg-layer layer-1"></div>
        <div class="hero-overlay"></div>
    </div>

    <div class="auth-wrapper">
        <div class="auth-card auth-card-step">
            <div class="auth-header">
                <img src="assets/images/logo.png" alt="JHCSC Library" class="auth-logo">
                <h1 class="auth-title">Create an Account</h1>
                <p class="auth-subtitle" id="stepSubtitle"><?php echo htmlspecialchars($stepSubtitles[$initialStep]); ?></p>
            </div>

            <!-- 3-Step Progress Indicator -->
            <div class="reg-stepper" role="navigation" aria-label="Registration progress">
                <button type="button" class="reg-step-item <?php echo $initialStep === 1 ? 'is-active' : ($initialStep > 1 ? 'is-done' : ''); ?>" data-step-nav="1" onclick="handleStepPillClick(1)">
                    <span class="reg-step-circle">
                        <span class="step-num">1</span>
                        <svg class="step-check" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </span>
                    <span class="reg-step-label">Personal</span>
                </button>

                <button type="button" class="reg-step-item <?php echo $initialStep === 2 ? 'is-active' : ($initialStep > 2 ? 'is-done' : ''); ?>" data-step-nav="2" onclick="handleStepPillClick(2)">
                    <span class="reg-step-circle">
                        <span class="step-num">2</span>
                        <svg class="step-check" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </span>
                    <span class="reg-step-label">School</span>
                </button>

                <button type="button" class="reg-step-item <?php echo $initialStep === 3 ? 'is-active' : ''; ?>" data-step-nav="3" onclick="handleStepPillClick(3)">
                    <span class="reg-step-circle">
                        <span class="step-num">3</span>
                        <svg class="step-check" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </span>
                    <span class="reg-step-label">Account</span>
                </button>
            </div>

            <?php if ($error !== ''): ?>
                <div class="alert alert-error" style="display:none;"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <form method="POST" action="register.php" id="registerForm" autocomplete="on" novalidate>
                <!-- STEP 1: Personal Info -->
                <div class="reg-step-pane <?php echo $initialStep === 1 ? 'is-active' : ''; ?>" data-step-pane="1">
                    <div class="form-group">
                        <label for="first_name">First Name</label>
                        <input
                            type="text"
                            id="first_name"
                            name="first_name"
                            placeholder="Enter your first name"
                            autocomplete="given-name"
                            value="<?php echo htmlspecialchars($first_name); ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="middle_name">Middle Initial <span class="opt">(Optional)</span></label>
                        <input
                            type="text"
                            id="middle_name"
                            name="middle_name"
                            maxlength="3"
                            placeholder="e.g. B."
                            autocomplete="additional-name"
                            value="<?php echo htmlspecialchars($middle_name); ?>"
                        >
                    </div>

                    <div class="form-group">
                        <label for="last_name">Last Name</label>
                        <input
                            type="text"
                            id="last_name"
                            name="last_name"
                            placeholder="Enter your last name"
                            autocomplete="family-name"
                            value="<?php echo htmlspecialchars($last_name); ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="gender">Gender</label>
                        <select id="gender" name="gender" required data-custom-select data-picker-title="Select Gender" data-inline-dropdown="up">
                            <option value="" disabled <?php echo $gender === '' ? 'selected' : ''; ?>>Select gender</option>
                            <option value="Male" <?php echo $gender === 'Male' ? 'selected' : ''; ?>>Male</option>
                            <option value="Female" <?php echo $gender === 'Female' ? 'selected' : ''; ?>>Female</option>
                        </select>
                    </div>

                    <div class="reg-step-actions">
                        <button type="button" class="btn-primary" onclick="nextStep()">
                            <span>Continue</span>
                            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="margin-left: 0.4rem;">
                                <line x1="5" y1="12" x2="19" y2="12"></line>
                                <polyline points="12 5 19 12 12 19"></polyline>
                            </svg>
                        </button>
                    </div>
                </div>

                <!-- STEP 2: School Info -->
                <div class="reg-step-pane <?php echo $initialStep === 2 ? 'is-active' : ''; ?>" data-step-pane="2">
                    <div class="form-group">
                        <label for="campus">Campus</label>
                        <select id="campus" name="campus" required onchange="handleCampusChange(this.value)" data-custom-select data-picker-title="Select Campus">
                            <option value="" disabled <?php echo !$hasCampusSelected ? 'selected' : ''; ?>>Select campus</option>
                            <?php foreach ($campuses as $cName): ?>
                                <option value="<?php echo htmlspecialchars($cName); ?>" <?php echo $campus === $cName ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($cName); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group <?php echo !$hasCampusSelected ? 'is-disabled' : ''; ?>" id="courseGroup">
                        <label for="course">Course / Program</label>
                        <select id="course" name="course" required onchange="handleCourseChange(this.value)" <?php echo !$hasCampusSelected ? 'disabled' : ''; ?> data-custom-select data-picker-title="Select Course / Program">
                            <option value="" disabled <?php echo $course === '' ? 'selected' : ''; ?>>
                                <?php echo $hasCampusSelected ? 'Select course' : 'Select campus first'; ?>
                            </option>
                            <?php foreach ($initialCourses as $cCode => $cLabel): ?>
                                <option value="<?php echo htmlspecialchars($cCode); ?>" <?php echo $course === $cCode ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($cLabel); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group <?php echo !$hasCourseSelected ? 'is-disabled' : ''; ?>" id="yearGroup">
                        <label for="year_level">Year Level</label>
                        <select id="year_level" name="year_level" required <?php echo !$hasCourseSelected ? 'disabled' : ''; ?> data-custom-select data-picker-title="Select Year Level">
                            <option value="" id="yearPlaceholderOpt" disabled <?php echo (!$hasCourseSelected || (int) $year_level === 0) ? 'selected' : ''; ?>>
                                <?php echo $hasCourseSelected ? 'Select year level' : 'Select course first'; ?>
                            </option>
                            <?php if ($hasCourseSelected): ?>
                                <option value="1" <?php echo (int) $year_level === 1 ? 'selected' : ''; ?>>1st Year</option>
                                <option value="2" <?php echo (int) $year_level === 2 ? 'selected' : ''; ?>>2nd Year</option>
                                <?php if ($initialMaxYear >= 3): ?>
                                    <option value="3" <?php echo (int) $year_level === 3 ? 'selected' : ''; ?>>3rd Year</option>
                                <?php endif; ?>
                                <?php if ($initialMaxYear >= 4): ?>
                                    <option value="4" <?php echo (int) $year_level === 4 ? 'selected' : ''; ?>>4th Year</option>
                                <?php endif; ?>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="reg-step-actions">
                        <button type="button" class="btn-step-back" onclick="prevStep()">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <line x1="19" y1="12" x2="5" y2="12"></line>
                                <polyline points="12 19 5 12 12 5"></polyline>
                            </svg>
                            <span>Back</span>
                        </button>
                        <button type="button" class="btn-primary" onclick="nextStep()">
                            <span>Continue</span>
                            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="margin-left: 0.4rem;">
                                <line x1="5" y1="12" x2="19" y2="12"></line>
                                <polyline points="12 5 19 12 12 19"></polyline>
                            </svg>
                        </button>
                    </div>
                </div>

                <!-- STEP 3: Account Login -->
                <div class="reg-step-pane <?php echo $initialStep === 3 ? 'is-active' : ''; ?>" data-step-pane="3">
                    <div class="form-group">
                        <label for="school_id">Student ID <span class="opt">(Used for sign in)</span></label>
                        <input
                            type="text"
                            id="school_id"
                            name="school_id"
                            placeholder="e.g. 2023-00142"
                            autocomplete="username"
                            value="<?php echo htmlspecialchars($school_id); ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="password">Password</label>
                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="At least 6 characters"
                                autocomplete="new-password"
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

                    <div class="form-group">
                        <label for="confirm_password">Confirm Password</label>
                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                placeholder="Repeat password"
                                autocomplete="new-password"
                                required
                            >
                            <button type="button" class="password-toggle" onclick="togglePassword('confirm_password', this)" aria-label="Show password" title="Show/Hide Password">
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

                    <div class="reg-step-actions">
                        <button type="button" class="btn-step-back" onclick="prevStep()">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                <line x1="19" y1="12" x2="5" y2="12"></line>
                                <polyline points="12 19 5 12 12 5"></polyline>
                            </svg>
                            <span>Back</span>
                        </button>
                        <button type="submit" class="btn-primary">Create Account</button>
                    </div>
                </div>
            </form>

            <div class="auth-footer">
                Already have an account? <a href="index.php">Sign In</a>
            </div>
        </div>
    </div>

    <script>
        const CAMPUS_COURSES = <?php echo json_encode($campusCoursesMap, JSON_UNESCAPED_UNICODE); ?>;
        const MASTERS_COURSES = <?php echo json_encode($mastersCodes, JSON_UNESCAPED_UNICODE); ?>;
        const STEP_SUBTITLES = <?php echo json_encode($stepSubtitles, JSON_UNESCAPED_UNICODE); ?>;
        const YEAR_LABELS = {
            1: '1st Year',
            2: '2nd Year',
            3: '3rd Year',
            4: '4th Year'
        };

        let currentStep = <?php echo (int) $initialStep; ?>;

        function markInvalid(field, message) {
            field.classList.add('input-invalid');
            const focusTarget = field._customTrigger || field;
            if (focusTarget && typeof focusTarget.focus === 'function') {
                focusTarget.focus();
            }
            if (typeof Toast !== 'undefined' && Toast.warning) {
                Toast.clear();
                Toast.warning(message);
            }
            return false;
        }

        function validateStep(step) {
            if (step === 1) {
                const firstName = document.getElementById('first_name');
                const middleInitial = document.getElementById('middle_name');
                const lastName = document.getElementById('last_name');
                const gender = document.getElementById('gender');
                const midRaw = middleInitial.value.trim().replace(/\.$/, '');

                if (firstName.value.trim() === '') {
                    return markInvalid(firstName, 'Please enter your first name.');
                }
                if (midRaw !== '' && !/^[a-zA-ZÑñ]$/.test(midRaw)) {
                    return markInvalid(middleInitial, 'Middle initial must be a single letter.');
                }
                if (lastName.value.trim() === '') {
                    return markInvalid(lastName, 'Please enter your last name.');
                }
                if (!gender.value) {
                    return markInvalid(gender, 'Please select your gender.');
                }
                return true;
            }

            if (step === 2) {
                const campus = document.getElementById('campus');
                const course = document.getElementById('course');
                const yearLevel = document.getElementById('year_level');

                if (!campus.value) {
                    return markInvalid(campus, 'Please select your campus.');
                }
                if (!course.value) {
                    return markInvalid(course, 'Please select your course or program.');
                }
                if (!yearLevel.value) {
                    return markInvalid(yearLevel, 'Please select your year level.');
                }
                return true;
            }

            if (step === 3) {
                const schoolId = document.getElementById('school_id');
                const password = document.getElementById('password');
                const confirmPw = document.getElementById('confirm_password');

                if (schoolId.value.trim() === '') {
                    return markInvalid(schoolId, 'Please enter your Student ID.');
                }
                if (password.value.length < 6) {
                    return markInvalid(password, 'Password must be at least 6 characters long.');
                }
                if (password.value !== confirmPw.value) {
                    return markInvalid(confirmPw, 'Passwords do not match.');
                }
                return true;
            }

            return true;
        }

        function goToStep(targetStep) {
            currentStep = targetStep;
            if (window.CustomSelectPicker) {
                window.CustomSelectPicker.closeAll();
            }

            document.querySelectorAll('[data-step-pane]').forEach(function (pane) {
                const pStep = parseInt(pane.getAttribute('data-step-pane'), 10);
                pane.classList.toggle('is-active', pStep === currentStep);
            });

            document.querySelectorAll('[data-step-nav]').forEach(function (pill) {
                const navStep = parseInt(pill.getAttribute('data-step-nav'), 10);
                pill.classList.toggle('is-active', navStep === currentStep);
                pill.classList.toggle('is-done', navStep < currentStep);
            });

            const subtitleEl = document.getElementById('stepSubtitle');
            if (subtitleEl && STEP_SUBTITLES[currentStep]) {
                subtitleEl.textContent = STEP_SUBTITLES[currentStep];
            }

            // Focus the first empty enabled field in the active step for smooth keyboard/mobile flow
            const activePane = document.querySelector('[data-step-pane="' + currentStep + '"]');
            if (activePane) {
                const firstEmpty = Array.from(activePane.querySelectorAll('input:not([disabled]), select:not([disabled])'))
                    .find(function (el) { return !el.value && el.id !== 'middle_name'; });
                if (firstEmpty && (window.innerWidth > 640 || !firstEmpty._customTrigger)) {
                    (firstEmpty._customTrigger || firstEmpty).focus();
                }
            }
        }

        function nextStep() {
            if (!validateStep(currentStep)) {
                return;
            }
            if (currentStep < 3) {
                goToStep(currentStep + 1);
            }
        }

        function prevStep() {
            if (currentStep > 1) {
                goToStep(currentStep - 1);
            }
        }

        function handleStepPillClick(stepNum) {
            // Allow clicking back onto any previously completed step
            if (stepNum < currentStep) {
                goToStep(stepNum);
            }
        }

        // Middle Initial live formatter: single uppercase letter + automatic trailing dot
        (function () {
            const middleInput = document.getElementById('middle_name');
            if (!middleInput) return;

            let prevLetter = middleInput.value.replace(/[^a-zA-ZÑñ]/g, '').charAt(0).toUpperCase();

            middleInput.addEventListener('input', function (e) {
                const inputType = e.inputType || '';
                if (inputType.indexOf('delete') === 0) {
                    middleInput.value = '';
                    prevLetter = '';
                    return;
                }

                const letters = middleInput.value.replace(/[^a-zA-ZÑñ]/g, '');
                if (letters.length === 0) {
                    middleInput.value = '';
                    prevLetter = '';
                    return;
                }

                let chosen;
                if (letters.length === 2 && prevLetter && letters.charAt(0).toUpperCase() === prevLetter) {
                    chosen = letters.charAt(1).toUpperCase();
                } else {
                    chosen = letters.charAt(0).toUpperCase();
                }

                prevLetter = chosen;
                middleInput.value = chosen + '.';
            });

            middleInput.addEventListener('blur', function () {
                const letters = middleInput.value.replace(/[^a-zA-ZÑñ]/g, '');
                prevLetter = letters ? letters.charAt(0).toUpperCase() : '';
                middleInput.value = prevLetter ? (prevLetter + '.') : '';
            });
        })();

        // Clear red validation ring as soon as the user types or picks an option
        document.querySelectorAll('#registerForm input, #registerForm select').forEach(function (el) {
            ['input', 'change'].forEach(function (evt) {
                el.addEventListener(evt, function () {
                    el.classList.remove('input-invalid');
                });
            });
        });

        // Handle Enter key & form submit cleanly across steps
        document.getElementById('registerForm').addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && currentStep < 3) {
                e.preventDefault();
                nextStep();
            }
        });

        document.getElementById('registerForm').addEventListener('submit', function (e) {
            if (currentStep < 3) {
                e.preventDefault();
                nextStep();
                return;
            }
            if (!validateStep(1)) {
                e.preventDefault();
                goToStep(1);
                return;
            }
            if (!validateStep(2)) {
                e.preventDefault();
                goToStep(2);
                return;
            }
            if (!validateStep(3)) {
                e.preventDefault();
            }
        });

        function populateYearOptions(maxYear) {
            const yearSelect = document.getElementById('year_level');
            const previousYear = parseInt(yearSelect.value, 10) || 0;

            yearSelect.innerHTML = '';

            const placeholderOpt = document.createElement('option');
            placeholderOpt.value = '';
            placeholderOpt.id = 'yearPlaceholderOpt';
            placeholderOpt.disabled = true;
            placeholderOpt.textContent = 'Select year level';
            yearSelect.appendChild(placeholderOpt);

            let matchedYear = false;
            for (let yr = 1; yr <= maxYear; yr++) {
                const opt = document.createElement('option');
                opt.value = String(yr);
                opt.textContent = YEAR_LABELS[yr];
                if (yr === previousYear) {
                    opt.selected = true;
                    matchedYear = true;
                }
                yearSelect.appendChild(opt);
            }

            if (!matchedYear) {
                placeholderOpt.selected = true;
            }
        }

        function handleCourseChange(selectedCourse) {
            const campusVal = document.getElementById('campus').value;
            const coursesObj = CAMPUS_COURSES[campusVal] || null;
            const hasValidCourse = Boolean(
                coursesObj &&
                selectedCourse &&
                Object.prototype.hasOwnProperty.call(coursesObj, selectedCourse)
            );
            const yearSelect = document.getElementById('year_level');
            const yearGroup = document.getElementById('yearGroup');

            if (!hasValidCourse) {
                yearSelect.disabled = true;
                yearGroup.classList.add('is-disabled');
                yearSelect.innerHTML = '<option value="" id="yearPlaceholderOpt" disabled selected>Select course first</option>';
                return;
            }

            const isMasters = MASTERS_COURSES.includes(selectedCourse);
            const maxYear = isMasters ? 2 : 4;
            populateYearOptions(maxYear);

            yearSelect.disabled = false;
            yearGroup.classList.remove('is-disabled');
            yearSelect.classList.remove('input-invalid');
        }

        function handleCampusChange(selectedCampus) {
            const courseSelect = document.getElementById('course');
            const courseGroup = document.getElementById('courseGroup');

            const coursesObj = CAMPUS_COURSES[selectedCampus] || null;

            if (!coursesObj) {
                courseSelect.disabled = true;
                courseGroup.classList.add('is-disabled');
                courseSelect.innerHTML = '<option value="" disabled selected>Select campus first</option>';
                handleCourseChange('');
                return;
            }

            const previousCourse = courseSelect.value;
            courseSelect.innerHTML = '';

            const placeholderOpt = document.createElement('option');
            placeholderOpt.value = '';
            placeholderOpt.disabled = true;
            placeholderOpt.textContent = 'Select course';
            courseSelect.appendChild(placeholderOpt);

            let matchedPrevious = false;
            Object.entries(coursesObj).forEach(function ([code, label]) {
                const opt = document.createElement('option');
                opt.value = code;
                opt.textContent = label;
                if (code === previousCourse) {
                    opt.selected = true;
                    matchedPrevious = true;
                }
                courseSelect.appendChild(opt);
            });

            if (!matchedPrevious) {
                placeholderOpt.selected = true;
            }

            courseSelect.disabled = false;
            courseGroup.classList.remove('is-disabled');
            courseSelect.classList.remove('input-invalid');

            handleCourseChange(matchedPrevious ? previousCourse : '');
        }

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
