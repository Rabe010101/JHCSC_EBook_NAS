<?php
/**
 * includes/campus_courses.php
 * Single source of truth for the 4 official JHCSC Campuses, their academic programs
 * (verified 1:1 against official JHCSC Program Offerings posters), and max year levels.
 */

function getJhcscCampusCoursesMap(): array {
    return [
        'Main Campus' => [
            'MAgDev' => 'MAgDev — Master of Agricultural Development',
            'MAED'   => 'MAED — Master of Arts in Education',
            'MSERM'  => 'MSERM — MS in Environmental Resource Management',
            'BSA'    => 'BSA — BS in Agriculture',
            'BSF'    => 'BSF — BS in Forestry',
            'BSES'   => 'BSES — BS in Environmental Science',
            'BSED'   => 'BSED — Bachelor of Secondary Education',
            'BEED'   => 'BEED — Bachelor of Elementary Education',
            'BSCE'   => 'BSCE — BS in Civil Engineering',
            'BSABE'  => 'BSABE — BS in Agricultural & Biosystems Eng.',
            'BSIT'   => 'BSIT — BS in Information Technology',
            'BAELS'  => 'BAELS — BA in English Language Studies',
            'BAPoS'  => 'BAPoS — BA in Political Science',
            'BSSW'   => 'BSSW — BS in Social Work',
        ],
        'Pagadian Campus' => [
            'JD'       => 'JD — Juris Doctor',
            'BSHM'     => 'BSHM — BS in Hotel Management',
            'BSTM'     => 'BSTM — BS in Tourism Management',
            'BSEntrep' => 'BSEntrep — BS in Entrepreneurship',
            'BSN'      => 'BSN — BS in Nursing',
            'BSIT'     => 'BSIT — BS in Information Technology',
        ],
        'Dumingag Campus' => [
            'MAgDev' => 'MAgDev — Master of Agricultural Development',
            'MAED'   => 'MAED — Master of Arts in Education',
            'BSA'    => 'BSA — BS in Agriculture',
            'BSED'   => 'BSED — Bachelor of Secondary Education',
            'BEED'   => 'BEED — Bachelor of Elementary Education',
            'BPED'   => 'BPED — Bachelor of Physical Education',
            'BSIT'   => 'BSIT — BS in Information Technology',
            'BSCRIM' => 'BSCRIM — BS in Criminology',
            'BSISM'  => 'BSISM — BS in Industrial Security Management',
        ],
        'Canuto MS Enerio Campus' => [
            'BSIT'   => 'BSIT — BS in Information Technology',
            'BTVTED' => 'BTVTED — Bachelor of Tech-Voc Teacher Ed.',
            'BTLED'  => 'BTLED — Bachelor of Tech. & Livelihood Ed.',
            'BIT'    => 'BIT — Bachelor of Industrial Technology',
        ],
    ];
}

/**
 * Graduate (Master's) program codes — 2-year curriculum (1st Year & 2nd Year).
 * All Undergraduate Bachelor's & Juris Doctor (JD) programs use 4 years (1st–4th Year).
 */
function getMastersCourseCodes(): array {
    return ['MAgDev', 'MAED', 'MSERM'];
}

function getProgramMaxYearLevel(string $courseCode): int {
    return in_array($courseCode, getMastersCourseCodes(), true) ? 2 : 4;
}

function getJhcscCampuses(): array {
    return array_keys(getJhcscCampusCoursesMap());
}

function getCoursesForCampus(string $campus): array {
    $map = getJhcscCampusCoursesMap();
    return $map[$campus] ?? [];
}

function getAllJhcscCourses(): array {
    $all = [];
    foreach (getJhcscCampusCoursesMap() as $courses) {
        foreach ($courses as $code => $label) {
            if (!isset($all[$code])) {
                $all[$code] = $label;
            }
        }
    }
    ksort($all);
    return $all;
}

/**
 * Match a raw campus label case-insensitively against the 4 official JHCSC campuses.
 */
function normalizeJhcscBookCampus(string $raw): string {
    $clean = trim(preg_replace('/\s+/', ' ', $raw));
    if ($clean === '') {
        return '';
    }
    $campuses = getJhcscCampuses();
    foreach ($campuses as $c) {
        if (strcasecmp($clean, $c) === 0) {
            return $c;
        }
    }
    $low = strtolower($clean);
    if (strpos($low, 'pagadian') !== false) {
        return 'Pagadian Campus';
    }
    if (strpos($low, 'dumingag') !== false) {
        return 'Dumingag Campus';
    }
    if (strpos($low, 'canuto') !== false || strpos($low, 'cmse') !== false || strpos($low, 'enerio') !== false) {
        return 'Canuto MS Enerio Campus';
    }
    if (strpos($low, 'main') !== false) {
        return 'Main Campus';
    }
    return '';
}

/**
 * Map an official JHCSC campus name to its standardized book code prefix (MAIN, PAG, DUM, CMSEC).
 */
function getJhcscCampusShortCode(string $campus): string {
    switch (normalizeJhcscBookCampus($campus)) {
        case 'Main Campus':
            return 'MAIN';
        case 'Pagadian Campus':
            return 'PAG';
        case 'Dumingag Campus':
            return 'DUM';
        case 'Canuto MS Enerio Campus':
            return 'CMSEC';
        default:
            return 'MAIN';
    }
}
