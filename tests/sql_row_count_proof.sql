-- Paste this in phpMyAdmin -> Database: nas_test -> SQL tab -> Click "Go"
-- Screenshot the result table for Part B.5 (Proof of database size at each level)

SELECT
    (SELECT COUNT(*) FROM students)          AS students,
    (SELECT COUNT(*) FROM ebook_loans)       AS ebook_loans,
    (SELECT COUNT(*) FROM reading_logs)      AS reading_logs,
    (SELECT COUNT(*) FROM student_favorites) AS student_favorites,
    (SELECT COUNT(*) FROM students)
    + (SELECT COUNT(*) FROM ebook_loans)
    + (SELECT COUNT(*) FROM reading_logs)
    + (SELECT COUNT(*) FROM student_favorites) AS total_db_records;
