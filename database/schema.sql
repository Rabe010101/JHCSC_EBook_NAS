-- JHCSC E-Book & NAS Library System
-- Database: `nas` (7 Tables)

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

-- 3. Subjects Table (Metadata Registry — No NAS Subfolders)
CREATE TABLE subjects (
    subject_id   INT AUTO_INCREMENT PRIMARY KEY,
    subject_name VARCHAR(100) NOT NULL,
    subject_code VARCHAR(20) NOT NULL,
    campus       VARCHAR(100) NOT NULL DEFAULT 'Main Campus',
    next_seq     INT NOT NULL DEFAULT 1,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_subject_name_campus (subject_name, campus),
    UNIQUE KEY uq_subject_code_campus (subject_code, campus)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. E-Books Table
CREATE TABLE ebooks (
    ebook_id               INT AUTO_INCREMENT PRIMARY KEY,
    subject_id             INT NOT NULL,
    book_code              VARCHAR(50) NOT NULL UNIQUE,
    librarian_id           INT NOT NULL,
    title                  VARCHAR(255) NOT NULL,
    author                 VARCHAR(255) DEFAULT NULL,
    publisher              VARCHAR(255) DEFAULT NULL,
    year_published_edition VARCHAR(100) DEFAULT NULL,
    language               VARCHAR(50) DEFAULT NULL,
    isbn                   VARCHAR(50) DEFAULT NULL,
    tags                   VARCHAR(500) DEFAULT NULL,
    description            TEXT DEFAULT NULL,
    file_path              VARCHAR(500) NOT NULL,
    cover_image            VARCHAR(255) DEFAULT NULL,
    status                 ENUM('active', 'archived') NOT NULL DEFAULT 'active',
    created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ebooks_subject
        FOREIGN KEY (subject_id) REFERENCES subjects(subject_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_ebooks_librarian
        FOREIGN KEY (librarian_id) REFERENCES librarians(librarian_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5. E-Book Loans Table
CREATE TABLE ebook_loans (
    loan_id     INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT NOT NULL,
    ebook_id    INT NOT NULL,
    borrowed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at  DATETIME NOT NULL,
    status      ENUM('active', 'expired') NOT NULL DEFAULT 'active',
    CONSTRAINT fk_loans_student
        FOREIGN KEY (student_id) REFERENCES students(student_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_loans_ebook
        FOREIGN KEY (ebook_id) REFERENCES ebooks(ebook_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 6. Reading Logs Table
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

-- 7. Student Favorites Table
CREATE TABLE student_favorites (
    favorite_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT NOT NULL,
    ebook_id    INT NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_student_ebook (student_id, ebook_id),
    CONSTRAINT fk_fav_student
        FOREIGN KEY (student_id) REFERENCES students(student_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_fav_ebook
        FOREIGN KEY (ebook_id) REFERENCES ebooks(ebook_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
