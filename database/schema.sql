-- JHCSC E-Book & NAS Library System (Pure NAS Book Catalog + 5 User/Circulation Tables)
-- Database: `nas` (5 Tables Only — E-Books & Subjects reside directly on NAS storage)

CREATE DATABASE IF NOT EXISTS `nas`
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_general_ci;

USE `nas`;

DROP TABLE IF EXISTS reading_logs;
DROP TABLE IF EXISTS student_favorites;
DROP TABLE IF EXISTS ebook_loans;
DROP TABLE IF EXISTS ebooks;
DROP TABLE IF EXISTS subjects;
DROP TABLE IF EXISTS librarians;
DROP TABLE IF EXISTS students;

-- 1. Students Table
CREATE TABLE students (
    student_id    INT AUTO_INCREMENT PRIMARY KEY,
    school_id     VARCHAR(30) NOT NULL UNIQUE,
    first_name    VARCHAR(100) NOT NULL,
    middle_name   VARCHAR(100) DEFAULT NULL,
    last_name     VARCHAR(100) NOT NULL,
    gender        ENUM('Male', 'Female') NOT NULL,
    campus        VARCHAR(100) NOT NULL,
    course        VARCHAR(50) NOT NULL,
    year_level    INT NOT NULL,
    email         VARCHAR(150) DEFAULT NULL,
    password_hash VARCHAR(255) NOT NULL,
    status        ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Librarians Table
CREATE TABLE librarians (
    librarian_id   INT AUTO_INCREMENT PRIMARY KEY,
    first_name     VARCHAR(100) NOT NULL,
    middle_name    VARCHAR(100) DEFAULT NULL,
    last_name      VARCHAR(100) NOT NULL,
    school_id      VARCHAR(30) NOT NULL UNIQUE,
    password_hash  VARCHAR(255) NOT NULL,
    status         ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. E-Book Loans Table (Linked to NAS files via `book_code`, e.g. `DUM-IT100-0001`)
CREATE TABLE ebook_loans (
    loan_id     INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT NOT NULL,
    book_code   VARCHAR(50) NOT NULL,
    borrowed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at  DATETIME NOT NULL,
    status      ENUM('active', 'expired') NOT NULL DEFAULT 'active',
    INDEX idx_loans_book_code (book_code),
    INDEX idx_loans_status_expires (status, expires_at),
    INDEX idx_loans_borrowed_at (borrowed_at),
    CONSTRAINT fk_loans_student
        FOREIGN KEY (student_id) REFERENCES students(student_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. Reading Logs Table (Auto-Resume Bookmarks per Loan)
CREATE TABLE reading_logs (
    log_id       INT AUTO_INCREMENT PRIMARY KEY,
    loan_id      INT NOT NULL,
    last_page    INT NOT NULL DEFAULT 1,
    last_read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_logs_loan
        FOREIGN KEY (loan_id) REFERENCES ebook_loans(loan_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5. Student Favorites Table (Linked to NAS files via `book_code`)
CREATE TABLE student_favorites (
    favorite_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT NOT NULL,
    book_code   VARCHAR(50) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_book_code (student_id, book_code),
    INDEX idx_fav_book_code (book_code),
    CONSTRAINT fk_fav_student
        FOREIGN KEY (student_id) REFERENCES students(student_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
