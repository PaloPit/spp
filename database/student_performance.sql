-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 16, 2026 at 09:06 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `student_performance`
--

-- --------------------------------------------------------

--
-- Table structure for table `advisor_notes`
--

CREATE TABLE `advisor_notes` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `student_record_id` bigint(20) UNSIGNED NOT NULL,
  `advisor_id` bigint(20) UNSIGNED DEFAULT NULL,
  `note` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `chat_messages`
--

CREATE TABLE `chat_messages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` bigint(20) UNSIGNED NOT NULL,
  `sender` enum('user','bot') NOT NULL,
  `content` text NOT NULL,
  `intent` varchar(32) DEFAULT NULL,
  `course_code` varchar(20) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `chat_messages`
--

INSERT INTO `chat_messages` (`id`, `user_id`, `sender`, `content`, `intent`, `course_code`, `created_at`) VALUES
(34, 1, 'bot', 'Hi Sarah! 👋 I\'m your AI Academic Assistant. Your overall predicted risk is **Medium Risk** with **1 course(s)** needing attention. Ask me *\"What is my problematic course?\"*, *\"Why this prediction?\"* or how to improve!', 'greeting', NULL, '2026-11-04 01:52:47'),
(35, 1, 'user', 'how is my academic performance in general', NULL, NULL, '2026-11-04 01:53:03'),
(36, 1, 'bot', '🤔 I\'m not sure about that. I can help with: your **problematic course**, **risk level**, **why** you got it, **predicted final mark**, individual marks, **attendance**, your **advisor** or **lecturer**, **what-if** scenarios and **how to improve**. I also know about **study skills**, **CGPA**, **internships**, the **topics of your courses** and can do quick **maths**. Try *\"How do I prepare for exams?\"*', 'fallback', NULL, '2026-11-04 01:53:03'),
(37, 1, 'user', '🎯 Predicted final mark?', NULL, NULL, '2026-11-04 02:22:53'),
(38, 1, 'bot', '🎯 **BAXI1234 - Computational Intelligence:** predicted final mark about **73.9 / 100** (grade **C**). Chance of failing: **0.0%**.\n\n🎯 **BAXI3413 - NATURAL LANGUAGE PROCESSING:** predicted final mark about **67.2 / 100** (grade **D**). Chance of failing: **4.2%**.\n\nThis is an estimate: the final exam (25% of the grade) isn\'t known yet, so the predicted mark is typically off by about ±3.7 marks.', 'final', NULL, '2026-11-04 02:22:53'),
(39, 1, 'user', '⚠️ What is my problematic course?', NULL, NULL, '2026-11-04 02:34:33'),
(40, 1, 'bot', '⚠️ **Course needing attention (1):**\n\n🟡 **1. BAXI3413 - NATURAL LANGUAGE PROCESSING** — Medium Risk\n• **Lecturer:** —\n• **Predicted final:** 67.2 (D)\n\n🟢 **On track:** BAXI1234 - Computational Intelligence\n\n💡 Ask *\"How can I improve?\"* for a plan.', 'problem', 'BAXI3413', '2026-11-04 02:34:33'),
(41, 1, 'user', 'how do i contact my lecturer?', NULL, NULL, '2026-11-04 19:17:42'),
(42, 1, 'bot', '👨‍🏫 **Your lecturer:**\n• BAXI3413 - NATURAL LANGUAGE PROCESSING — **not assigned**', 'lecturer', 'BAXI3413', '2026-11-04 19:17:42'),
(43, 1, 'user', 'what action should i take for now', NULL, NULL, '2026-11-04 19:18:12'),
(44, 1, 'bot', '🤔 I\'m not sure about that. I can help with: your **problematic course**, **risk level**, **why** you got it, **predicted final mark**, individual marks, **attendance**, your **advisor** or **lecturer**, **what-if** scenarios and **how to improve**. I also know about **study skills**, **CGPA**, **internships**, the **topics of your courses** and can do quick **maths**. Try *\"How do I prepare for exams?\"*', 'fallback', NULL, '2026-11-04 19:18:12');

-- --------------------------------------------------------

--
-- Table structure for table `courses`
--

CREATE TABLE `courses` (
  `id` int(10) UNSIGNED NOT NULL,
  `code` varchar(20) NOT NULL,
  `name` varchar(150) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `courses`
--

INSERT INTO `courses` (`id`, `code`, `name`, `created_at`) VALUES
(1, 'BAXI2123', 'COMPUTATIONAL INTELLIGENCE', '2026-11-03 20:31:26'),
(2, 'BAXI3413', 'NATURAL LANGUAGE PROCESSING', '2026-11-04 01:15:06'),
(3, 'BAXI3533', 'ARTIFICIAL INTELLIGENCE PROJECT MANAGEMENT', '2026-11-04 01:15:06'),
(4, 'BAXU2113', 'ALGORITHM ANALYSIS', '2026-11-04 01:15:06'),
(5, 'BAXI2223', 'MACHINE LEARNING', '2026-11-04 01:15:06'),
(6, 'BAXI1113', 'ARTIFICIAL INTELLIGENCE', '2026-11-04 01:15:06'),
(7, 'BAXU3113', 'OBJECT-ORIENTED PROGRAMMING', '2026-11-04 01:15:06'),
(8, 'BAXI1213', 'LINEAR ALGEBRA & DISCRETE MATHEMATICS', '2026-11-04 01:15:06'),
(9, 'BAXU1213', 'OPERATING SYSTEM', '2026-11-04 01:15:06'),
(10, 'BAXU1233', 'GRAPHIC VISUALIZATION AND COMPUTATIONAL MODELING', '2026-11-04 01:15:06'),
(25, 'BAXI2123', 'COMPUTATIONAL INTELLIGENCE', '2026-11-12 11:32:52'),
(26, 'BAXI2123', 'COMPUTATIONAL INTELLIGENCE', '2026-11-12 11:32:52'),
(27, 'BAXI3413', 'NATURAL LANGUAGE PROCESSING', '2026-11-12 11:32:52'),
(28, 'BAXI3413', 'NATURAL LANGUAGE PROCESSING', '2026-11-12 11:32:52'),
(29, 'BAXI3533', 'ARTIFICIAL INTELLIGENCE PROJECT MANAGEMENT', '2026-11-12 11:32:52'),
(30, 'BAXI3533', 'ARTIFICIAL INTELLIGENCE PROJECT MANAGEMENT', '2026-11-12 11:32:52'),
(31, 'BAXU2113', 'ALGORITHM ANALYSIS', '2026-11-12 11:32:52'),
(32, 'BAXU2113', 'ALGORITHM ANALYSIS', '2026-11-12 11:32:52'),
(33, 'BAXI2223', 'MACHINE LEARNING', '2026-11-12 11:32:52'),
(34, 'BAXI2223', 'MACHINE LEARNING', '2026-11-12 11:32:52'),
(35, 'BAXI1113', 'ARTIFICIAL INTELLIGENCE', '2026-11-12 11:32:52'),
(36, 'BAXI1113', 'ARTIFICIAL INTELLIGENCE', '2026-11-12 11:32:52'),
(37, 'BAXU3113', 'OBJECT-ORIENTED PROGRAMMING', '2026-11-12 11:32:52'),
(38, 'BAXU3113', 'OBJECT-ORIENTED PROGRAMMING', '2026-11-12 11:32:52'),
(39, 'BAXI1213', 'LINEAR ALGEBRA & DISCRETE MATHEMATICS', '2026-11-12 11:32:52'),
(40, 'BAXI1213', 'LINEAR ALGEBRA & DISCRETE MATHEMATICS', '2026-11-12 11:32:52'),
(41, 'BAXU1213', 'OPERATING SYSTEM', '2026-11-12 11:32:52'),
(42, 'BAXU1213', 'OPERATING SYSTEM', '2026-11-12 11:32:52'),
(43, 'BAXU1233', 'GRAPHIC VISUALIZATION AND COMPUTATIONAL MODELING', '2026-11-12 11:32:52'),
(44, 'BAXU1233', 'GRAPHIC VISUALIZATION AND COMPUTATIONAL MODELING', '2026-11-12 11:32:52');

-- --------------------------------------------------------

--
-- Table structure for table `course_lecturers`
--

CREATE TABLE `course_lecturers` (
  `course_id` int(10) UNSIGNED NOT NULL,
  `lecturer_id` bigint(20) UNSIGNED NOT NULL,
  `added_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `course_lecturers`
--

INSERT INTO `course_lecturers` (`course_id`, `lecturer_id`, `added_at`) VALUES
(1, 2, '2026-11-11 14:44:15'),
(2, 8, '2026-11-11 14:44:15'),
(3, 11, '2026-11-11 14:44:15'),
(4, 13, '2026-11-11 14:44:15'),
(5, 14, '2026-11-11 14:44:15'),
(6, 15, '2026-11-11 14:44:15'),
(7, 2, '2026-11-11 14:44:15'),
(8, 8, '2026-11-11 14:44:15'),
(9, 18, '2026-11-11 14:44:15'),
(10, 19, '2026-11-11 14:44:15'),
(25, 11, '2026-11-12 11:32:52'),
(26, 15, '2026-11-12 11:32:52'),
(27, 13, '2026-11-12 11:32:52'),
(28, 20, '2026-11-12 11:32:52'),
(29, 14, '2026-11-12 11:32:52'),
(30, 21, '2026-11-12 11:32:52'),
(31, 16, '2026-11-12 11:32:52'),
(32, 22, '2026-11-12 11:32:52'),
(33, 17, '2026-11-12 11:32:52'),
(34, 23, '2026-11-12 11:32:52'),
(35, 18, '2026-11-12 11:32:52'),
(36, 24, '2026-11-12 11:32:52'),
(37, 16, '2026-11-12 11:32:52'),
(38, 19, '2026-11-12 11:32:52'),
(39, 17, '2026-11-12 11:32:52'),
(40, 20, '2026-11-12 11:32:52'),
(41, 21, '2026-11-12 11:32:52'),
(42, 22, '2026-11-12 11:32:52'),
(43, 23, '2026-11-12 11:32:52'),
(44, 24, '2026-11-12 11:32:52');

-- --------------------------------------------------------

--
-- Table structure for table `enrollments`
--

CREATE TABLE `enrollments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `student_record_id` bigint(20) UNSIGNED NOT NULL,
  `course_id` int(10) UNSIGNED NOT NULL,
  `semester` varchar(20) NOT NULL DEFAULT 'Current',
  `attendance_pct` decimal(5,2) DEFAULT NULL,
  `midterm_score` decimal(5,2) DEFAULT NULL,
  `assignments_avg` decimal(5,2) DEFAULT NULL,
  `quizzes_avg` decimal(5,2) DEFAULT NULL,
  `participation_score` decimal(5,2) DEFAULT NULL,
  `projects_score` decimal(5,2) DEFAULT NULL,
  `final_score` decimal(5,2) DEFAULT NULL,
  `updated_by` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ;

--
-- Dumping data for table `enrollments`
--

INSERT INTO `enrollments` (`id`, `student_record_id`, `course_id`, `semester`, `attendance_pct`, `midterm_score`, `assignments_avg`, `quizzes_avg`, `participation_score`, `projects_score`, `final_score`, `updated_by`, `created_at`, `updated_at`) VALUES
(48, 1, 1, '2026/1', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-12 17:47:57', '2026-11-12 17:47:57'),
(49, 1, 31, '2026/1', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-12 21:56:24', '2026-11-12 21:56:24'),
(50, 1, 30, '2026/1', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-12 21:56:29', '2026-11-12 21:56:29'),
(51, 1, 2, '2026/1', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-12 21:56:36', '2026-11-12 21:56:36');

-- --------------------------------------------------------

--
-- Table structure for table `ml_models`
--

CREATE TABLE `ml_models` (
  `id` int(10) UNSIGNED NOT NULL,
  `name` varchar(100) NOT NULL,
  `version` varchar(30) NOT NULL,
  `algorithm` varchar(150) NOT NULL,
  `artifact_path` varchar(255) NOT NULL,
  `trained_rows` int(10) UNSIGNED NOT NULL,
  `accuracy` decimal(5,4) DEFAULT NULL,
  `high_risk_recall` decimal(5,4) DEFAULT NULL,
  `metrics` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metrics`)),
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `trained_at` datetime NOT NULL,
  `registered_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `ml_models`
--

INSERT INTO `ml_models` (`id`, `name`, `version`, `algorithm`, `artifact_path`, `trained_rows`, `accuracy`, `high_risk_recall`, `metrics`, `is_active`, `trained_at`, `registered_at`) VALUES
(1, 'Early-warning risk model', '20261028.0738', 'Multinomial logistic regression + ridge score regression', 'ml/models/risk_model.json', 5000, 0.6880, 0.7321, '{\"holdout_rows\":1000,\"holdout\":{\"accuracy\":0.688,\"balanced_accuracy\":0.6832,\"macro_f1\":0.608,\"high_risk_recall\":0.7321,\"log_loss\":0.5479},\"confusion_matrix\":[[41,15,0],[75,195,82],[6,134,452]],\"confusion_labels\":[\"High Risk\",\"Medium Risk\",\"Low Risk\"],\"per_class\":{\"High Risk\":{\"recall\":0.732,\"precision\":0.336,\"support\":56},\"Medium Risk\":{\"recall\":0.554,\"precision\":0.567,\"support\":352},\"Low Risk\":{\"recall\":0.764,\"precision\":0.846,\"support\":592}},\"score_regression\":{\"mae\":3.69,\"r2\":0.647},\"majority_baseline_accuracy\":0.592,\"benchmark\":[{\"model\":\"Logistic Regression\",\"inputs\":\"5 assessment scores\",\"accuracy\":0.72,\"balanced_accuracy\":0.5645,\"macro_f1\":0.582,\"high_risk_recall\":0.25,\"log_loss\":0.5479},{\"model\":\"Random Forest\",\"inputs\":\"5 assessment scores\",\"accuracy\":0.72,\"balanced_accuracy\":0.5399,\"macro_f1\":0.5609,\"high_risk_recall\":0.1607,\"log_loss\":0.5672},{\"model\":\"Gradient Boosting\",\"inputs\":\"5 assessment scores\",\"accuracy\":0.722,\"balanced_accuracy\":0.5803,\"macro_f1\":0.6035,\"high_risk_recall\":0.3036,\"log_loss\":0.5803}],\"input_tests\":[{\"inputs\":\"5 assessment scores\",\"accuracy\":0.72,\"balanced_accuracy\":0.5645,\"macro_f1\":0.582,\"high_risk_recall\":0.25,\"log_loss\":0.5479},{\"inputs\":\"+ attendance\",\"accuracy\":0.72,\"balanced_accuracy\":0.5642,\"macro_f1\":0.5808,\"high_risk_recall\":0.25,\"log_loss\":0.547},{\"inputs\":\"+ attendance, study hours, stress, sleep\",\"accuracy\":0.719,\"balanced_accuracy\":0.5582,\"macro_f1\":0.5769,\"high_risk_recall\":0.2321,\"log_loss\":0.5482}],\"permutation_importance\":{\"midterm\":0.1725,\"assignments\":0.1231,\"quizzes\":0.0652,\"participation\":0.0604,\"projects\":0.4733},\"class_balance\":{\"High Risk\":0.0558,\"Medium Risk\":0.352,\"Low Risk\":0.5922},\"min_high_recall_target\":0.75}', 0, '2026-10-28 08:38:58', '2026-11-02 21:13:45'),
(2, 'Early-warning risk model', '20261112.2127', 'Multinomial logistic regression + ridge score regression', 'ml/models/risk_model.json', 5000, 0.6760, 0.7794, '{\"holdout_rows\":1000,\"holdout\":{\"accuracy\":0.676,\"balanced_accuracy\":0.6298,\"macro_f1\":0.6357,\"high_risk_recall\":0.7794,\"log_loss\":0.6486},\"confusion_matrix\":[[318,90,0],[113,297,51],[0,70,61]],\"confusion_labels\":[\"High Risk\",\"Medium Risk\",\"Low Risk\"],\"per_class\":{\"High Risk\":{\"recall\":0.779,\"precision\":0.738,\"support\":408},\"Medium Risk\":{\"recall\":0.644,\"precision\":0.65,\"support\":461},\"Low Risk\":{\"recall\":0.466,\"precision\":0.545,\"support\":131}},\"score_regression\":{\"mae\":3.74,\"r2\":0.642},\"majority_baseline_accuracy\":0.461,\"benchmark\":[{\"model\":\"Logistic Regression\",\"inputs\":\"5 assessment scores\",\"accuracy\":0.682,\"balanced_accuracy\":0.6198,\"macro_f1\":0.6334,\"high_risk_recall\":0.7377,\"log_loss\":0.6486},{\"model\":\"Random Forest\",\"inputs\":\"5 assessment scores\",\"accuracy\":0.657,\"balanced_accuracy\":0.588,\"macro_f1\":0.6023,\"high_risk_recall\":0.7132,\"log_loss\":0.6749},{\"model\":\"Gradient Boosting\",\"inputs\":\"5 assessment scores\",\"accuracy\":0.663,\"balanced_accuracy\":0.5962,\"macro_f1\":0.6108,\"high_risk_recall\":0.7181,\"log_loss\":0.6793}],\"input_tests\":[{\"inputs\":\"5 assessment scores\",\"accuracy\":0.682,\"balanced_accuracy\":0.6198,\"macro_f1\":0.6334,\"high_risk_recall\":0.7377,\"log_loss\":0.6486},{\"inputs\":\"+ attendance\",\"accuracy\":0.681,\"balanced_accuracy\":0.6207,\"macro_f1\":0.6347,\"high_risk_recall\":0.7328,\"log_loss\":0.6491},{\"inputs\":\"+ attendance, study hours, stress, sleep\",\"accuracy\":0.678,\"balanced_accuracy\":0.6169,\"macro_f1\":0.6303,\"high_risk_recall\":0.7377,\"log_loss\":0.6503}],\"permutation_importance\":{\"midterm\":0.189,\"assignments\":0.1404,\"quizzes\":0.0606,\"participation\":0.0646,\"projects\":0.5972},\"class_balance\":{\"High Risk\":0.4078,\"Medium Risk\":0.4614,\"Low Risk\":0.1308},\"min_high_recall_target\":0.75}', 1, '2026-11-12 22:27:18', '2026-11-12 21:43:32');

-- --------------------------------------------------------

--
-- Table structure for table `predictions`
--

CREATE TABLE `predictions` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `enrollment_id` bigint(20) UNSIGNED NOT NULL,
  `model_id` int(10) UNSIGNED NOT NULL,
  `risk_level` enum('High Risk','Medium Risk','Low Risk') NOT NULL,
  `prob_high` decimal(6,4) NOT NULL,
  `prob_medium` decimal(6,4) NOT NULL,
  `prob_low` decimal(6,4) NOT NULL,
  `predicted_total` decimal(5,2) NOT NULL,
  `predicted_grade` char(1) NOT NULL,
  `inputs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`inputs`)),
  `is_current` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `student_records`
--

CREATE TABLE `student_records` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `matric_no` varchar(50) NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `department` varchar(100) DEFAULT NULL,
  `advisor_id` bigint(20) UNSIGNED DEFAULT NULL,
  `study_hours_per_week` decimal(4,1) DEFAULT NULL,
  `stress_level` tinyint(3) UNSIGNED DEFAULT NULL,
  `sleep_hours` decimal(3,1) DEFAULT NULL,
  `created_by` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ;

--
-- Dumping data for table `student_records`
--

INSERT INTO `student_records` (`id`, `matric_no`, `full_name`, `department`, `advisor_id`, `study_hours_per_week`, `stress_level`, `sleep_hours`, `created_by`, `created_at`, `updated_at`) VALUES
(1, 'B152510042', 'Sarah Adriana', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-04 19:51:56', '2026-11-04 19:51:56'),
(2, 'B152510334', 'Asni Nazirah', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(3, 'B032410054', 'Hazrill Izkhwan', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(4, 'B152600001', 'Nur Aisyah Rahman', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(5, 'B152600002', 'Muhammad Danish Hakim', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(6, 'B152600003', 'Nurul Izzati Ahmad', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(7, 'B152600004', 'Amirul Haziq Hassan', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(8, 'B152600005', 'Dayangku Nur Afiqah', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(9, 'B152600006', 'Muhammad Aqil Firdaus', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(10, 'B152600007', 'Siti Nur Amirah', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(11, 'B152600008', 'Adam Harith Zulkifli', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(12, 'B152600009', 'Nur Farhana Ismail', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(13, 'B152600010', 'Daniel Lim Wei Jian', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(14, 'B152600011', 'Alya Sofea Roslan', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(15, 'B152600012', 'Muhammad Iqbal Azman', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(16, 'B152600013', 'Nur Syafiqah Jamal', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(17, 'B152600014', 'Arif Danial Mokhtar', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(18, 'B152600015', 'Puteri Balqis Zainal', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(19, 'B152600016', 'Jonathan Lee Jun Kai', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(20, 'B152600017', 'Nur Athirah Abdullah', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(21, 'B152600018', 'Muhammad Fikri Salleh', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(22, 'B152600019', 'Nadia Natasha Karim', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(23, 'B152600020', 'Irfan Hakimi Yusof', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(24, 'B152600021', 'Nur Maisarah Omar', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(25, 'B152600022', 'Amir Danish Shukri', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(26, 'B152600023', 'Chong Mei Xin', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(27, 'B152600024', 'Muhammad Aiman Rosli', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(28, 'B152600025', 'Nur Hidayah Kamaruddin', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(29, 'B152600026', 'Afiq Imran Zakaria', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(30, 'B152600027', 'Siti Hajar Mahmud', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(31, 'B152600028', 'Rayyan Iskandar', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(32, 'B152600029', 'Nur Imanina Khalid', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(33, 'B152600030', 'Muhammad Hariz Nordin', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(34, 'B152600031', 'Tan Jia Hui', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(35, 'B152600032', 'Nur Aqilah Hamdan', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(36, 'B152600033', 'Syed Adam Syahmi', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(37, 'B152600034', 'Aina Maisarah Musa', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(38, 'B152600035', 'Muhammad Arif Hakim', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(39, 'B152600036', 'Nurul Ain Sofea', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(40, 'B152600037', 'Farid Danish Abdullah', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(41, 'B152600038', 'Lim Xin Yi', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(42, 'B152600039', 'Siti Khadijah Azmi', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(43, 'B152600040', 'Haziq Firdaus Rahim', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(44, 'B152600041', 'Nur Amirah Zulkarnain', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(45, 'B152600042', 'Muhammad Luqman Hakim', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(46, 'B152600043', 'Kavitha A/P Rajan', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(47, 'B152600044', 'Nur Sabrina Latif', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(48, 'B152600045', 'Amirul Syafiq Ismail', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(49, 'B152600046', 'Izzah Nabila Hassan', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15'),
(50, 'B152600047', 'Muhammad Afiq Razi', NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-11 14:44:15', '2026-11-11 14:44:15');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `user_id` varchar(50) NOT NULL,
  `email` varchar(254) NOT NULL,
  `phone` varchar(20) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('lecturer','advisor','student','admin') NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `full_name`, `user_id`, `email`, `phone`, `password_hash`, `role`, `created_at`) VALUES
(1, 'Sarah Adriana', 'B152510042', 'sarah@gmail.com', '0102814199', '$2y$10$U3n8uC4IAz0ch5dkaqGPAekupZu7flJjdgYEVRsRZYWHycvM3FF5q', 'student', '2026-10-26 03:39:09'),
(2, 'Dr. Khairul Anwar', 'ST0001', 'khairul@gmail.com', '0123456789', '$2y$10$wWP2.cEvX0JU8/Trf0jJ7O10d5nmwF2UKQQNO5s9gq.qcSkHQ3YnS', 'lecturer', '2026-10-28 08:17:36'),
(8, 'Dr Nur Insyirah', 'ST0002', 'insyirah@gmail.com', '0114326789', '$2y$10$HeQj/BVJDiIa9.TDi6mMP.EXa3w3mBot7WCyMHFf5psz1V8FFc1xO', 'lecturer', '2026-11-03 21:36:00'),
(9, 'Asni Nazirah', 'B152510334', 'nazirah@gmail.com', '0136548756', '$2y$12$UhcPVY/n9KSDc87wIYcQU.HoEfEg2EGeAoVqvRFkGX3DxGNG0PTsW', 'student', '2026-11-04 01:05:05'),
(10, 'Hazrill Izkhwan', 'B032410054', 'hazrill@gmail.com', '0146542376', '$2y$12$ng37um.gGjpoIbJ4yRckAuDmqP//nVR65aDySlcFQvDLC9.N/tBni', 'student', '2026-11-04 01:06:03'),
(11, 'Dr Atira Ismail', 'ST0003', 'atira@gmail.com', '0156548791', '$2y$10$LJtPkA/5fTq0YlU2IUJ5PuxB3Ob5ceKPD0nmNbnf4LQdHmCYT9NAe', 'lecturer', '2026-11-04 01:25:53'),
(12, 'Dr Zaki', 'AD0001', 'zaki@gmail.com', '0198765432', '$2y$12$3IIj77bvWzLuiQ2quyiim.ujmxq/ddzP/P2xoSWOhXLyH4pFqZWkK', 'advisor', '2026-11-04 02:49:20'),
(13, 'Dr. Amirul Faiz', 'ST0004', 'amirul.lecturer04@demo.edu.my', '0123000004', '$2y$12$2He6M/B8q07I8mE12zlOz.zSXq7LK8TEYsVJYtyr3vaeGhIXNUgZW', 'lecturer', '2026-11-04 19:32:59'),
(14, 'Dr. Nurul Huda', 'ST0005', 'nurul.lecturer05@demo.edu.my', '0123000005', '$2y$12$MUj6sg2ZVb2hLSFfwGiRcenXHt9/hmfN3tSomlBBf6pYZAoWddPFm', 'lecturer', '2026-11-04 19:32:59'),
(15, 'Dr. Daniel Wong', 'ST0006', 'daniel.lecturer06@demo.edu.my', '0123000006', '$2y$12$LyAozQpRKEnvgOfNMLsXJupvndtxZn9IynxMSsIz7jwoS8AlcLyMK', 'lecturer', '2026-11-04 19:32:59'),
(16, 'Dr. Siti Mariam', 'ST0007', 'siti.lecturer07@demo.edu.my', '0123000007', '$2y$12$ZhQIeIDXIiWu/h20rn5aP.u1/ZipG/n05IG9XObCqpva4KnRu8vhO', 'lecturer', '2026-11-04 19:32:59'),
(17, 'Dr. Hafiz Rahman', 'ST0008', 'hafiz.lecturer08@demo.edu.my', '0123000008', '$2y$12$dhmdgq9aTjRymkqyUkHQjO7oy8v02v2XuwfCuVOzOuooaPaMXdJA6', 'lecturer', '2026-11-04 19:32:59'),
(18, 'Dr. Aina Syuhada', 'ST0009', 'aina.lecturer09@demo.edu.my', '0123000009', '$2y$12$K6r4tgCTn7/S2b/C6ZoczeRPDpEddA5JSrpNLAbj8O.X8TewpcMqe', 'lecturer', '2026-11-04 19:32:59'),
(19, 'Dr. Muhammad Firdaus', 'ST0010', 'muhammad.lecturer10@demo.edu.my', '0123000010', '$2y$12$Rj669N9rqH74NXjmdSfcJue4AhOT31WzOjnolsnzBiUjJQT00TXFq', 'lecturer', '2026-11-04 19:32:59'),
(20, 'Dr. Lim Wei Han', 'ST0011', 'lim.lecturer11@demo.edu.my', '0123000011', '$2y$12$OoyavvaQXkA2Lq.eCISda.FBr.MHbrxoi6Gv/EG3Pj0udgyir1uVe', 'lecturer', '2026-11-04 19:32:59'),
(21, 'Dr. Farah Nadia', 'ST0012', 'farah.lecturer12@demo.edu.my', '0123000012', '$2y$12$DZaQRpclYZ3/FOYHV9p3puW1EJGPkwThI2kDlqru0FGMO/lYgldla', 'lecturer', '2026-11-04 19:32:59'),
(22, 'Dr. Azlan Zulkifli', 'ST0013', 'azlan.lecturer13@demo.edu.my', '0123000013', '$2y$12$lrapnsWiDJyneDVgfgWIb.bv/9xDW68ggJg901F5Bcsm5uEr9h/qO', 'lecturer', '2026-11-04 19:32:59'),
(23, 'Dr. Kavitha Raj', 'ST0014', 'kavitha.lecturer14@demo.edu.my', '0123000014', '$2y$12$R0h6fQ32EmqSPcmovgx6P.Eq4kgVzl.lM66iyYnRdMN2xBipv8NPi', 'lecturer', '2026-11-04 19:32:59'),
(24, 'Dr. Izzat Hakimi', 'ST0015', 'izzat.lecturer15@demo.edu.my', '0123000015', '$2y$12$NAnMgljFvwE3fmx3RBIz7OWk5U8W8lsruV/OtBsMqb6W8GaMLcN7G', 'lecturer', '2026-11-04 19:32:59'),
(25, 'Nur Aisyah Rahman', 'B152600001', 'nur.01@student.demo', '0112000001', '$2y$12$gF3Qw9CXTMB9s5R7bp37XOYpBfRGa3LMfdd1h88i90fs9dzCQoHdi', 'student', '2026-11-04 19:32:59'),
(26, 'Muhammad Danish Hakim', 'B152600002', 'muhammad.02@student.demo', '0112000002', '$2y$12$Frp.DDUCei8XDOf5EU5xQup0.HkeQ9Ipg.o4nLrvS7N8SinPmkohu', 'student', '2026-11-04 19:32:59'),
(27, 'Nurul Izzati Ahmad', 'B152600003', 'nurul.03@student.demo', '0112000003', '$2y$12$Wj8SZSpAtI56YDUE4QLs/uOXUvfRwyJSkkF2KIVRJKRYGdXj.4VT2', 'student', '2026-11-04 19:32:59'),
(28, 'Amirul Haziq Hassan', 'B152600004', 'amirul.04@student.demo', '0112000004', '$2y$12$rS0kOrOIEbbArBeOnSxEZuD7om9mrdg.x99x7jIwQnffcgSulrrlW', 'student', '2026-11-04 19:32:59'),
(29, 'Dayangku Nur Afiqah', 'B152600005', 'dayangku.05@student.demo', '0112000005', '$2y$12$ihKkz5AJJIoO.bWiInwfP.iohVguoWzQdNffyqTAd0V18CnNEBGHm', 'student', '2026-11-04 19:32:59'),
(30, 'Muhammad Aqil Firdaus', 'B152600006', 'muhammad.06@student.demo', '0112000006', '$2y$12$Vw8V/6OnZ.z9YYb3N78WOufaU3rVz9DhU9k0Zv1CRqYq7JyB5Caoy', 'student', '2026-11-04 19:32:59'),
(31, 'Siti Nur Amirah', 'B152600007', 'siti.07@student.demo', '0112000007', '$2y$12$VTGvejkkGXgHFliNrhx.DO/6ovEt2wIJwJQys1IYvZAKefLXj51Ra', 'student', '2026-11-04 19:32:59'),
(32, 'Adam Harith Zulkifli', 'B152600008', 'adam.08@student.demo', '0112000008', '$2y$12$ZkZitvxnmRPSsCN7peJ.2ex4Tyz5qkx1TG5pZRXzWYlwtUQaQlD4K', 'student', '2026-11-04 19:32:59'),
(33, 'Nur Farhana Ismail', 'B152600009', 'nur.09@student.demo', '0112000009', '$2y$12$PcBf5K2z5UAqsWthREAB6O1YFRTVhEYq40w56E9t1iO9RiHn5a6oG', 'student', '2026-11-04 19:32:59'),
(34, 'Daniel Lim Wei Jian', 'B152600010', 'daniel.10@student.demo', '0112000010', '$2y$12$TKRqIDq8HfNiAIY0LkrLCe.o1zzkPJ795V04c3y8MWgZpBc370lMi', 'student', '2026-11-04 19:32:59'),
(35, 'Alya Sofea Roslan', 'B152600011', 'alya.11@student.demo', '0112000011', '$2y$12$YAnDH4KNIC.pLUQoUG4m..FMTVDuikiIeJrxOEEGF9/DNHEGe.ajO', 'student', '2026-11-04 19:32:59'),
(36, 'Muhammad Iqbal Azman', 'B152600012', 'muhammad.12@student.demo', '0112000012', '$2y$12$v3hw7lbHBiJyGu1UvBPlsuIt/5jg4Ug8/Maiw.76q/Lx7hBNPh1dy', 'student', '2026-11-04 19:32:59'),
(37, 'Nur Syafiqah Jamal', 'B152600013', 'nur.13@student.demo', '0112000013', '$2y$12$HBWIA9tcY6L6kVYb5VnHLO6aulzm857Ssq7QFBhf0gjQSu1HqQu86', 'student', '2026-11-04 19:32:59'),
(38, 'Arif Danial Mokhtar', 'B152600014', 'arif.14@student.demo', '0112000014', '$2y$12$3uXWWBu.8cdESGy4c/bsXOHa3rnec8APbbDa8GNYl/UwuQ8xA9C3K', 'student', '2026-11-04 19:32:59'),
(39, 'Puteri Balqis Zainal', 'B152600015', 'puteri.15@student.demo', '0112000015', '$2y$12$68l0.CZhU2Jg1MLsk5QW3OqBBytageJVgL9eXboixovXS1EbVWKUq', 'student', '2026-11-04 19:32:59'),
(40, 'Jonathan Lee Jun Kai', 'B152600016', 'jonathan.16@student.demo', '0112000016', '$2y$12$7bzYK2ezoFabchq6f5zWy.FgelxGghQCtCeY8Bbp2gt3/2DaMsPrm', 'student', '2026-11-04 19:32:59'),
(41, 'Nur Athirah Abdullah', 'B152600017', 'nur.17@student.demo', '0112000017', '$2y$12$r6zEo9OlYw/0UqRQfxFRFurmaL1KLS5HzEVHLtvZjX/bqe/eGo9SK', 'student', '2026-11-04 19:32:59'),
(42, 'Muhammad Fikri Salleh', 'B152600018', 'muhammad.18@student.demo', '0112000018', '$2y$12$FcDfy0pBrDF5nhaEPyozkumQ49VvuFylM6fdFpmlSw8BFS1qvAd1G', 'student', '2026-11-04 19:32:59'),
(43, 'Nadia Natasha Karim', 'B152600019', 'nadia.19@student.demo', '0112000019', '$2y$12$TeeyTCqffbEpjUnLfB07Q.kWgGGw.uxjmEzlOdkjvPHUMqCSWfYZO', 'student', '2026-11-04 19:32:59'),
(44, 'Irfan Hakimi Yusof', 'B152600020', 'irfan.20@student.demo', '0112000020', '$2y$12$CzsN7QvpkIqS57p/YKuGjuZCsu1amvm3ysktj.9W9I6zckB88cdr6', 'student', '2026-11-04 19:32:59'),
(45, 'Nur Maisarah Omar', 'B152600021', 'nur.21@student.demo', '0112000021', '$2y$12$fyrYk99bWaxdqOfUjYekkuH8gQ2ksVToKLYa1Wbo2Og2ORAPOdtBC', 'student', '2026-11-04 19:32:59'),
(46, 'Amir Danish Shukri', 'B152600022', 'amir.22@student.demo', '0112000022', '$2y$12$xfh402082sMX8mjVqAYfQ.5CQNBQ8FeOnLxIyNc3uaaOG452qm4Wy', 'student', '2026-11-04 19:32:59'),
(47, 'Chong Mei Xin', 'B152600023', 'chong.23@student.demo', '0112000023', '$2y$12$/Hn7PvrNs782A/S5plpuE.Kib0/RK7xMOgmDLCE3NJfs.dMGWxTaO', 'student', '2026-11-04 19:32:59'),
(48, 'Muhammad Aiman Rosli', 'B152600024', 'muhammad.24@student.demo', '0112000024', '$2y$12$QX9sWpcvJtH71nZTfInHO.65zpgW0dRhjGu4NJIsoAQcknaJpZwSi', 'student', '2026-11-04 19:32:59'),
(49, 'Nur Hidayah Kamaruddin', 'B152600025', 'nur.25@student.demo', '0112000025', '$2y$12$pWW9LcygatsM4Cyu2f7Jyec0ecif3FcEqdrYNTUdxAm7CP./7IVWa', 'student', '2026-11-04 19:32:59'),
(50, 'Afiq Imran Zakaria', 'B152600026', 'afiq.26@student.demo', '0112000026', '$2y$12$C0JCf/2NTLRsL6I/HH2xT.nid6Z/W/ukjKTBNMcRxDFfwBPfts4ju', 'student', '2026-11-04 19:32:59'),
(51, 'Siti Hajar Mahmud', 'B152600027', 'siti.27@student.demo', '0112000027', '$2y$12$wwspi06Gir70qoYFh58.xuJjM4lDlkjK4XLO2bYH0MzSYHBv7y4bu', 'student', '2026-11-04 19:32:59'),
(52, 'Rayyan Iskandar', 'B152600028', 'rayyan.28@student.demo', '0112000028', '$2y$12$mQn.Bp7eVyVXjIWDb7x4t.jddsUOlASpBQ7Z.cP9DiHhZVTbBqOcC', 'student', '2026-11-04 19:32:59'),
(53, 'Nur Imanina Khalid', 'B152600029', 'nur.29@student.demo', '0112000029', '$2y$12$t6RPEOWV7TSezq8nyyMHVuDmhtbw4BOwO3w0PRvpoaAb7b5baPAZy', 'student', '2026-11-04 19:32:59'),
(54, 'Muhammad Hariz Nordin', 'B152600030', 'muhammad.30@student.demo', '0112000030', '$2y$12$ja/mHV9m9EjANhw/q4BwwuM5rtjC4Yo4xfSJFfUdD.QlXZGZDSNcO', 'student', '2026-11-04 19:32:59'),
(55, 'Tan Jia Hui', 'B152600031', 'tan.31@student.demo', '0112000031', '$2y$12$bnKhFrAC1LX4vkQ3N5bI.Od8em5eON/xHHnegHTLgo4krbry7qLP6', 'student', '2026-11-04 19:32:59'),
(56, 'Nur Aqilah Hamdan', 'B152600032', 'nur.32@student.demo', '0112000032', '$2y$12$tpADddjJMSIljmmBF93RkOE0hsX/lBhprQIUCupwAGzHDZ20clYZW', 'student', '2026-11-04 19:32:59'),
(57, 'Syed Adam Syahmi', 'B152600033', 'syed.33@student.demo', '0112000033', '$2y$12$3I7qC1GWWEy66UEYkScDxuVJXM1SbYv3OI08I96c5rA5CeDt3ybrW', 'student', '2026-11-04 19:32:59'),
(58, 'Aina Maisarah Musa', 'B152600034', 'aina.34@student.demo', '0112000034', '$2y$12$CaoHrFMGcM.AWp9q/6YMn.vyKA6p0aGCQA3hgFDqViJUBXS6DeRZW', 'student', '2026-11-04 19:32:59'),
(59, 'Muhammad Arif Hakim', 'B152600035', 'muhammad.35@student.demo', '0112000035', '$2y$12$aCiXXK0fGE7qeLUOzBQy6.oCrnzE7qReK8qdCG28uurTJ7v0CY./O', 'student', '2026-11-04 19:32:59'),
(60, 'Nurul Ain Sofea', 'B152600036', 'nurul.36@student.demo', '0112000036', '$2y$12$.EjTaHCxaDjAO7sW9WLqbe6WslEe0xPeUMp2lgouovM/3SpEck8C6', 'student', '2026-11-04 19:32:59'),
(61, 'Farid Danish Abdullah', 'B152600037', 'farid.37@student.demo', '0112000037', '$2y$12$t6fDhhGHkRW5pGM8S9cNbuoHLWLCz/e6tZhR02iKpVuxWWwZgHvmi', 'student', '2026-11-04 19:32:59'),
(62, 'Lim Xin Yi', 'B152600038', 'lim.38@student.demo', '0112000038', '$2y$12$YyXoyzTfObWQCw9HExtv/uF6x64XGehtfslcuxHYK4jlVXLufr9Ue', 'student', '2026-11-04 19:32:59'),
(63, 'Siti Khadijah Azmi', 'B152600039', 'siti.39@student.demo', '0112000039', '$2y$12$hN2BCpEkdCeSQWvIk5p9D.ferJN9WygC5QxU8sTUTSboT6vKPhF5y', 'student', '2026-11-04 19:32:59'),
(64, 'Haziq Firdaus Rahim', 'B152600040', 'haziq.40@student.demo', '0112000040', '$2y$12$GKg8q83hTxoPfCyCZ1d1VewFpn13L7yLOqJUZ9RPpk8IFWlPXAjsK', 'student', '2026-11-04 19:32:59'),
(65, 'Nur Amirah Zulkarnain', 'B152600041', 'nur.41@student.demo', '0112000041', '$2y$12$nQIwvoVnBW/FcTwnsn9DXeJyoLzmgtuvCRaPDbkI.xiR8tFdIT31G', 'student', '2026-11-04 19:32:59'),
(66, 'Muhammad Luqman Hakim', 'B152600042', 'muhammad.42@student.demo', '0112000042', '$2y$12$jcUnDcjWDRsr0uqb/lpAuuPU.WRd1GE30XIA9PoR3xlGO2M9LSXuu', 'student', '2026-11-04 19:32:59'),
(67, 'Kavitha A/P Rajan', 'B152600043', 'kavitha.43@student.demo', '0112000043', '$2y$12$r7oyOcHZrrJ53kIX3yVUXODtdooe6f9xOkB722qtS7o6Aa8HCjcoy', 'student', '2026-11-04 19:32:59'),
(68, 'Nur Sabrina Latif', 'B152600044', 'nur.44@student.demo', '0112000044', '$2y$12$SJrQ7mV7Qrto9yNrFDofZuReuWbNzw2g2H/t6OBYk3frRvWEC4UXi', 'student', '2026-11-04 19:32:59'),
(69, 'Amirul Syafiq Ismail', 'B152600045', 'amirul.45@student.demo', '0112000045', '$2y$12$tG/t4cDQpiHwi4HN4N2SguGLI0f6clKTU0OrGV9N/EAEc0D0Ytpg2', 'student', '2026-11-04 19:32:59'),
(70, 'Izzah Nabila Hassan', 'B152600046', 'izzah.46@student.demo', '0112000046', '$2y$12$3yi/0.0aBQWqbm1/QflU8umpcMxgMF2CGvCVE6wYyERXA2ecunyOu', 'student', '2026-11-04 19:32:59'),
(71, 'Muhammad Afiq Razi', 'B152600047', 'muhammad.47@student.demo', '0112000047', '$2y$12$WYKNlL.anRnJcKrbc.tDF.TCiwy7XCAb./zetH45cdeO8tC/V1I4m', 'student', '2026-11-04 19:32:59');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `advisor_notes`
--
ALTER TABLE `advisor_notes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_notes_student` (`student_record_id`,`created_at`),
  ADD KEY `fk_notes_advisor` (`advisor_id`);

--
-- Indexes for table `chat_messages`
--
ALTER TABLE `chat_messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_chat_user` (`user_id`,`id`);

--
-- Indexes for table `courses`
--
ALTER TABLE `courses`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_courses_code` (`code`);

--
-- Indexes for table `course_lecturers`
--
ALTER TABLE `course_lecturers`
  ADD PRIMARY KEY (`course_id`,`lecturer_id`),
  ADD UNIQUE KEY `uq_cl_single_lecturer` (`course_id`),
  ADD KEY `idx_cl_lecturer` (`lecturer_id`);

--
-- Indexes for table `enrollments`
--
ALTER TABLE `enrollments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_enrollment` (`student_record_id`,`course_id`,`semester`),
  ADD KEY `idx_enrollments_course` (`course_id`),
  ADD KEY `fk_enr_updated_by` (`updated_by`);

--
-- Indexes for table `ml_models`
--
ALTER TABLE `ml_models`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_ml_models_version` (`version`),
  ADD KEY `idx_ml_models_active` (`is_active`);

--
-- Indexes for table `predictions`
--
ALTER TABLE `predictions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_predictions_current` (`enrollment_id`,`is_current`),
  ADD KEY `idx_predictions_risk` (`is_current`,`risk_level`),
  ADD KEY `fk_pred_model` (`model_id`);

--
-- Indexes for table `student_records`
--
ALTER TABLE `student_records`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_student_records_matric` (`matric_no`),
  ADD KEY `idx_student_records_advisor` (`advisor_id`),
  ADD KEY `fk_sr_created_by` (`created_by`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_users_user_id` (`user_id`),
  ADD UNIQUE KEY `uq_users_email` (`email`),
  ADD UNIQUE KEY `uq_users_phone` (`phone`),
  ADD KEY `idx_users_role` (`role`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `advisor_notes`
--
ALTER TABLE `advisor_notes`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `chat_messages`
--
ALTER TABLE `chat_messages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=45;

--
-- AUTO_INCREMENT for table `courses`
--
ALTER TABLE `courses`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=45;

--
-- AUTO_INCREMENT for table `enrollments`
--
ALTER TABLE `enrollments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ml_models`
--
ALTER TABLE `ml_models`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `predictions`
--
ALTER TABLE `predictions`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `student_records`
--
ALTER TABLE `student_records`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=72;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `advisor_notes`
--
ALTER TABLE `advisor_notes`
  ADD CONSTRAINT `fk_notes_advisor` FOREIGN KEY (`advisor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_notes_student` FOREIGN KEY (`student_record_id`) REFERENCES `student_records` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `chat_messages`
--
ALTER TABLE `chat_messages`
  ADD CONSTRAINT `fk_chat_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `course_lecturers`
--
ALTER TABLE `course_lecturers`
  ADD CONSTRAINT `fk_cl_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_cl_lecturer` FOREIGN KEY (`lecturer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `enrollments`
--
ALTER TABLE `enrollments`
  ADD CONSTRAINT `fk_enr_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`),
  ADD CONSTRAINT `fk_enr_student` FOREIGN KEY (`student_record_id`) REFERENCES `student_records` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_enr_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `predictions`
--
ALTER TABLE `predictions`
  ADD CONSTRAINT `fk_pred_enrollment` FOREIGN KEY (`enrollment_id`) REFERENCES `enrollments` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_pred_model` FOREIGN KEY (`model_id`) REFERENCES `ml_models` (`id`);

--
-- Constraints for table `student_records`
--
ALTER TABLE `student_records`
  ADD CONSTRAINT `fk_sr_advisor` FOREIGN KEY (`advisor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_sr_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
