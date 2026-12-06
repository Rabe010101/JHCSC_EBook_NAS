-- MariaDB dump 10.19  Distrib 10.4.27-MariaDB, for Win64 (AMD64)
--
-- Host: localhost    Database: nas
-- ------------------------------------------------------
-- Server version	10.4.27-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `ebook_loans`
--

DROP TABLE IF EXISTS `ebook_loans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ebook_loans` (
  `loan_id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `book_code` varchar(50) NOT NULL DEFAULT '',
  `borrowed_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  `status` enum('active','expired') NOT NULL DEFAULT 'active',
  PRIMARY KEY (`loan_id`),
  KEY `fk_loans_student` (`student_id`),
  KEY `idx_loans_book_code` (`book_code`),
  CONSTRAINT `fk_loans_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `ebook_loans`
--

LOCK TABLES `ebook_loans` WRITE;
/*!40000 ALTER TABLE `ebook_loans` DISABLE KEYS */;
INSERT INTO `ebook_loans` VALUES (1,5,'DUM-IT100-0001','2026-11-20 12:03:17','2026-11-27 12:03:17','expired'),(2,7,'DUM-IT201-0003','2026-11-20 16:08:15','2026-11-27 16:08:15','expired'),(7,5,'DUM-EDUC102-0002','2026-11-22 17:05:42','2026-11-29 17:05:42','expired'),(8,5,'DUM-IT201-0004','2026-11-22 22:20:43','2026-11-29 22:20:43','expired'),(10,15,'DUM-IT100-0003','2026-12-01 12:23:02','2026-12-08 12:23:02','active'),(11,5,'DUM-IT201-0003','2026-12-01 16:12:38','2026-12-08 16:12:38','active'),(12,15,'DUM-IT201-0003','2026-12-01 16:13:19','2026-12-08 16:13:19','active'),(13,15,'DUM-IT201-0004','2026-12-01 16:15:56','2026-12-08 16:15:56','active'),(14,5,'DUM-IT201-0002','2026-12-01 16:25:52','2026-12-08 16:25:52','active');
/*!40000 ALTER TABLE `ebook_loans` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `librarians`
--

DROP TABLE IF EXISTS `librarians`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `librarians` (
  `librarian_id` int(11) NOT NULL AUTO_INCREMENT,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `school_id` varchar(30) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`librarian_id`),
  UNIQUE KEY `school_id` (`school_id`)
) ENGINE=InnoDB AUTO_INCREMENT=19 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `librarians`
--

LOCK TABLES `librarians` WRITE;
/*!40000 ALTER TABLE `librarians` DISABLE KEYS */;
INSERT INTO `librarians` VALUES (1,'Shienalie','S.','Lubon','librarian@jhcsc.edu.ph','$2y$10$HBq9Sgh/NtgHmRkwlR0RyeL4RGpvCxQhA1bYdXHvuImMMAWwOBvvq','active','2026-10-18 20:47:16'),(10,'Repe','M.','Ronaldo','676767','$2y$10$5g2IpkWzOldxChu60ZNn/O21u7G8i9k3RTI/MYTeWI23SYbY99mL2','active','2026-11-22 18:31:58');
/*!40000 ALTER TABLE `librarians` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `reading_logs`
--

DROP TABLE IF EXISTS `reading_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `reading_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `last_page` int(11) NOT NULL DEFAULT 1,
  `last_read_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`),
  KEY `fk_logs_loan` (`loan_id`),
  CONSTRAINT `fk_logs_loan` FOREIGN KEY (`loan_id`) REFERENCES `ebook_loans` (`loan_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `reading_logs`
--

LOCK TABLES `reading_logs` WRITE;
/*!40000 ALTER TABLE `reading_logs` DISABLE KEYS */;
INSERT INTO `reading_logs` VALUES (1,1,330,'2026-11-20 12:03:45'),(2,2,1,'2026-11-20 16:08:17'),(7,7,1,'2026-11-22 17:05:45'),(9,10,1,'2026-12-01 12:23:04'),(10,11,1,'2026-12-01 16:12:42'),(11,12,1,'2026-12-01 16:13:21'),(12,14,1,'2026-12-01 16:26:45');
/*!40000 ALTER TABLE `reading_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `student_favorites`
--

DROP TABLE IF EXISTS `student_favorites`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `student_favorites` (
  `favorite_id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `book_code` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`favorite_id`),
  UNIQUE KEY `uq_student_book_code` (`student_id`,`book_code`),
  KEY `idx_fav_book_code` (`book_code`),
  CONSTRAINT `fk_fav_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `student_favorites`
--

LOCK TABLES `student_favorites` WRITE;
/*!40000 ALTER TABLE `student_favorites` DISABLE KEYS */;
INSERT INTO `student_favorites` VALUES (1,5,'DUM-IT100-0001','2026-11-20 12:03:20'),(7,7,'DUM-FL4-0001','2026-11-20 16:08:59'),(13,5,'DUM-EDUC102-0002','2026-11-22 17:05:59');
/*!40000 ALTER TABLE `student_favorites` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `students`
--

DROP TABLE IF EXISTS `students`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `students` (
  `student_id` int(11) NOT NULL AUTO_INCREMENT,
  `school_id` varchar(30) NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `last_name` varchar(100) NOT NULL,
  `gender` enum('Male','Female') NOT NULL,
  `campus` varchar(100) NOT NULL,
  `course` varchar(50) NOT NULL,
  `year_level` int(11) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`student_id`),
  UNIQUE KEY `school_id` (`school_id`)
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `students`
--

LOCK TABLES `students` WRITE;
/*!40000 ALTER TABLE `students` DISABLE KEYS */;
INSERT INTO `students` VALUES (5,'44121','Jan','Carlo','Rabe','Male','Pagadian Campus','BSIT',4,'$2y$10$wRb64h.yVRcRtOJqQt6MbO6LfN.YdQ41BaErCOo5j1tQ89DJbXbke','active','2026-11-01 16:15:32'),(7,'2022-043848','Josie Gumera Oliveros','G.','Oliveros','Female','Pagadian Campus','BSIT',4,'$2y$10$Ke8171vxcHcxTkqzZsDVReJGMK82PmOjNy1mEJr1rgKNa2mAB79EG','active','2026-11-20 16:07:22'),(12,'6767','Justine','B.','Rabe','Female','Main Campus','BSF',4,'$2y$10$Of0ZZx2.ZPxEpwqZ4PBG3Ox//KLRvvGugaHd2UQtH/Rxqb6cUxYE2','active','2026-11-22 17:07:25'),(15,'44178','Ronaldo','M.','Repe','Male','Pagadian Campus','BSIT',4,'$2y$10$9.TDWnW3bi5WvRXR2kBg6ejHAB4yZqIgIP/v/Ld0ewMmKGedfEqTC','active','2026-12-01 12:22:24');
/*!40000 ALTER TABLE `students` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Dumping routines for database 'nas'
--
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-01 21:17:44
