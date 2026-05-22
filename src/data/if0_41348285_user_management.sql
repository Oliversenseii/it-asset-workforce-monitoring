-- phpMyAdmin SQL Dump
-- version 4.9.0.1
-- https://www.phpmyadmin.net/
--
-- Host: sql203.infinityfree.com
-- Generation Time: May 22, 2026 at 02:10 PM
-- Server version: 11.4.10-MariaDB
-- PHP Version: 7.2.22

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET AUTOCOMMIT = 0;
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `if0_41348285_user_management`
--

-- --------------------------------------------------------

--
-- Table structure for table `admin_webmail`
--

CREATE TABLE `admin_webmail` (
  `id` int(11) NOT NULL,
  `full_name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(500) NOT NULL,
  `notes` text DEFAULT NULL,
  `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `admin_webmail`
--

INSERT INTO `admin_webmail` (`id`, `full_name`, `email`, `password`, `notes`, `is_archived`, `created_by`, `created_at`, `updated_at`) VALUES
(1, 'Ame, Virginia', 'Virginia@archerscontactsolutions.com', '$2y$10$i9IY0Om0tv53zasq6Qvn.uZtE4fLsQRc0YoUd4zuxJFckR9f9mr.m', '', 0, 2, '2026-02-22 16:33:40', '2026-02-22 16:36:11'),
(2, 'Ame, Samuelson', 'sammy@archerscontactsolutions.com', '$2y$10$.CGrnqeRUC8dhjwyjHfG2ebm8Q46Pq1XZ9xgFWJGxioNRSsUy47SK', '', 0, 2, '2026-02-22 16:36:56', '2026-02-27 00:50:28');

-- --------------------------------------------------------

--
-- Table structure for table `announcements`
--

CREATE TABLE `announcements` (
  `id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `content` text NOT NULL,
  `priority` enum('Low','Normal','High','Urgent') NOT NULL DEFAULT 'Normal',
  `category` enum('General','Maintenance','Update','Policy','Emergency','Other') NOT NULL DEFAULT 'General',
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `send_email` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `announcements`
--

INSERT INTO `announcements` (`id`, `title`, `content`, `priority`, `category`, `created_by`, `created_at`, `expires_at`, `is_active`, `send_email`) VALUES
(6, 'Sample', 'Sample', 'High', 'Policy', 2, '2026-02-28 19:55:27', '2026-04-01 03:54:00', 1, 1);

-- --------------------------------------------------------

--
-- Table structure for table `announcement_attachments`
--

CREATE TABLE `announcement_attachments` (
  `id` int(11) NOT NULL,
  `announcement_id` int(11) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` int(11) NOT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `announcement_recipients`
--

CREATE TABLE `announcement_recipients` (
  `id` int(11) NOT NULL,
  `announcement_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `announcement_recipients`
--

INSERT INTO `announcement_recipients` (`id`, `announcement_id`, `user_id`, `is_read`, `read_at`, `created_at`) VALUES
(46, 6, 3, 0, NULL, '2026-02-28 19:55:27'),
(47, 6, 4, 0, NULL, '2026-02-28 19:55:27'),
(48, 6, 6, 0, NULL, '2026-02-28 19:55:27'),
(49, 6, 11, 0, NULL, '2026-02-28 19:55:27'),
(50, 6, 12, 0, NULL, '2026-02-28 19:55:27'),
(51, 6, 13, 0, NULL, '2026-02-28 19:55:27'),
(52, 6, 14, 0, NULL, '2026-02-28 19:55:27'),
(53, 6, 5, 0, NULL, '2026-02-28 19:55:27'),
(54, 6, 7, 0, NULL, '2026-02-28 19:55:27'),
(55, 6, 8, 0, NULL, '2026-02-28 19:55:27'),
(56, 6, 9, 0, NULL, '2026-02-28 19:55:27'),
(57, 6, 10, 0, NULL, '2026-02-28 19:55:27'),
(58, 6, 15, 0, NULL, '2026-02-28 19:55:27'),
(59, 6, 16, 0, NULL, '2026-02-28 19:55:27');

-- --------------------------------------------------------

--
-- Table structure for table `attendance_records`
--

CREATE TABLE `attendance_records` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `work_date` date NOT NULL,
  `shift_id` int(11) DEFAULT NULL,
  `clock_in` datetime DEFAULT NULL,
  `clock_out` datetime DEFAULT NULL,
  `break1_start` datetime DEFAULT NULL,
  `break1_end` datetime DEFAULT NULL,
  `lunch_start` datetime DEFAULT NULL,
  `lunch_end` datetime DEFAULT NULL,
  `break2_start` datetime DEFAULT NULL,
  `break2_end` datetime DEFAULT NULL,
  `meeting_start` datetime DEFAULT NULL,
  `meeting_end` datetime DEFAULT NULL,
  `coaching_start` datetime DEFAULT NULL,
  `coaching_end` datetime DEFAULT NULL,
  `work_mode` enum('Onsite','WFH') NOT NULL DEFAULT 'Onsite',
  `special_events` text DEFAULT NULL,
  `total_hours` decimal(5,2) DEFAULT NULL,
  `status` enum('Present','Absent','Late','Half Day','Leave') NOT NULL DEFAULT 'Present',
  `notes` text DEFAULT NULL,
  `edited_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `attendance_records`
--

INSERT INTO `attendance_records` (`id`, `user_id`, `work_date`, `shift_id`, `clock_in`, `clock_out`, `break1_start`, `break1_end`, `lunch_start`, `lunch_end`, `break2_start`, `break2_end`, `meeting_start`, `meeting_end`, `coaching_start`, `coaching_end`, `work_mode`, `special_events`, `total_hours`, `status`, `notes`, `edited_by`, `created_at`, `updated_at`) VALUES
(53, 2, '2026-03-11', NULL, '2026-03-11 02:04:00', '2026-03-11 21:58:33', '2026-03-11 21:56:41', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Onsite', NULL, '19.90', 'Present', '', 2, '2026-03-10 18:04:32', '2026-03-11 13:58:32'),
(54, 3, '2026-03-11', NULL, '2026-03-11 22:25:24', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Onsite', NULL, NULL, 'Present', NULL, NULL, '2026-03-11 14:25:24', '2026-03-11 14:25:24'),
(55, 2, '2026-03-17', NULL, '2026-03-17 23:47:54', '2026-03-17 23:48:16', '2026-03-17 23:48:06', '2026-03-17 23:48:11', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Onsite', NULL, '0.00', 'Present', NULL, NULL, '2026-03-17 15:47:55', '2026-03-17 15:48:17'),
(56, 2, '2026-03-24', NULL, '2026-03-24 04:18:00', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Onsite', NULL, NULL, 'Present', '', 2, '2026-03-23 20:18:25', '2026-03-23 20:19:30'),
(57, 2, '2026-04-18', NULL, '2026-04-18 04:55:58', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Onsite', NULL, NULL, 'Present', NULL, NULL, '2026-04-17 20:55:59', '2026-04-17 20:55:59'),
(58, 2, '2026-04-27', NULL, '2026-04-27 22:30:48', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Onsite', NULL, NULL, 'Present', NULL, NULL, '2026-04-27 14:30:47', '2026-04-27 14:30:47'),
(59, 2, '2026-05-02', NULL, '2026-05-02 22:52:42', '2026-05-02 22:54:13', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Onsite', NULL, '0.02', 'Present', NULL, NULL, '2026-05-02 14:52:42', '2026-05-02 14:54:13'),
(60, 10, '2026-05-02', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Onsite', NULL, NULL, 'Present', '', 2, '2026-05-02 14:54:33', '2026-05-02 14:54:33');

-- --------------------------------------------------------

--
-- Table structure for table `equipment_history`
--

CREATE TABLE `equipment_history` (
  `id` int(11) NOT NULL,
  `equipment_id` int(11) NOT NULL,
  `equipment_name` varchar(255) NOT NULL,
  `quantity_before` int(11) NOT NULL,
  `quantity_after` int(11) NOT NULL,
  `action` varchar(50) NOT NULL,
  `changed_by` int(11) DEFAULT NULL,
  `changed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `equipment_history`
--

INSERT INTO `equipment_history` (`id`, `equipment_id`, `equipment_name`, `quantity_before`, `quantity_after`, `action`, `changed_by`, `changed_at`, `notes`) VALUES
(57, 28, 'Monitor', 0, 44, 'CREATED', 2, '2026-02-16 10:49:44', 'New equipment added. Status: Available=0, In Use=44, Defective=0, In Pedestal=0, Not Used=0'),
(58, 29, 'Keyboard', 0, 31, 'CREATED', 2, '2026-02-16 10:50:59', 'New equipment added. Status: Available=0, In Use=24, Defective=0, In Pedestal=7, Not Used=0'),
(59, 30, 'Monitor', 0, 30, 'CREATED', 2, '2026-02-16 10:54:54', 'New equipment added. Status: Available=0, In Use=29, Defective=1, In Pedestal=0, Not Used=0'),
(60, 31, 'Keyboard', 0, 32, 'CREATED', 2, '2026-02-16 10:54:54', 'New equipment added. Status: Available=12, In Use=20, Defective=0, In Pedestal=0, Not Used=0'),
(61, 32, 'Mouse', 0, 35, 'CREATED', 2, '2026-02-16 11:01:42', 'New equipment added. Status: Available=0, In Use=33, Defective=0, In Pedestal=2, Not Used=0'),
(62, 33, 'Mouse', 0, 36, 'CREATED', 2, '2026-02-16 11:03:15', 'New equipment added. Status: Available=10, In Use=24, Defective=2, In Pedestal=0, Not Used=0'),
(63, 34, 'Headset', 0, 58, 'CREATED', 3, '2026-02-17 00:26:10', 'New equipment added. Status: Available=0, In Use=45, Defective=5, In Pedestal=8, Not Used=0'),
(64, 35, 'Web Cam', 0, 33, 'CREATED', 2, '2026-02-17 19:17:31', 'New equipment added. Status: Available=0, In Use=28, Defective=0, In Pedestal=5, Not Used=0'),
(65, 36, 'HDMI', 0, 42, 'CREATED', 2, '2026-02-17 19:17:55', 'New equipment added. Status: Available=0, In Use=40, Defective=0, In Pedestal=2, Not Used=0'),
(66, 37, 'VGA', 0, 21, 'CREATED', 2, '2026-02-17 19:24:20', 'New equipment added. Status: Available=0, In Use=0, Defective=0, In Pedestal=21, Not Used=0'),
(67, 38, 'Switch 16 ports', 0, 3, 'CREATED', 2, '2026-02-17 19:24:20', 'New equipment added. Status: Available=0, In Use=3, Defective=0, In Pedestal=0, Not Used=0'),
(68, 39, 'Switch 4 ports', 0, 7, 'CREATED', 2, '2026-02-17 19:24:20', 'New equipment added. Status: Available=0, In Use=7, Defective=0, In Pedestal=0, Not Used=0'),
(69, 40, 'HDD', 0, 1, 'CREATED', 2, '2026-02-17 19:24:20', 'New equipment added. Status: Available=0, In Use=0, Defective=0, In Pedestal=1, Not Used=0'),
(70, 41, 'SSD', 0, 0, 'CREATED', 2, '2026-02-17 19:25:15', 'New equipment added. Status: Available=0, In Use=0, Defective=0, In Pedestal=0, Not Used=0'),
(71, 42, 'RAM', 0, 1, 'CREATED', 2, '2026-02-17 19:25:36', 'New equipment added. Status: Available=0, In Use=0, Defective=0, In Pedestal=1, Not Used=0');

-- --------------------------------------------------------

--
-- Table structure for table `equipment_inventory`
--

CREATE TABLE `equipment_inventory` (
  `id` int(11) NOT NULL,
  `equipment_name` varchar(255) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 0,
  `quantity_available` int(11) NOT NULL DEFAULT 0,
  `quantity_in_use` int(11) NOT NULL DEFAULT 0,
  `quantity_defective` int(11) NOT NULL DEFAULT 0,
  `quantity_in_pedestal` int(11) NOT NULL DEFAULT 0,
  `quantity_not_used` int(11) NOT NULL DEFAULT 0,
  `date_of_inventory` date NOT NULL,
  `date_of_check` date DEFAULT NULL,
  `type_of_equipment` varchar(100) DEFAULT NULL,
  `office` enum('Camerino','Guevarra') DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('Available','In Use','Defective','Pedestal') DEFAULT 'Available',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `equipment_inventory`
--

INSERT INTO `equipment_inventory` (`id`, `equipment_name`, `quantity`, `quantity_available`, `quantity_in_use`, `quantity_defective`, `quantity_in_pedestal`, `quantity_not_used`, `date_of_inventory`, `date_of_check`, `type_of_equipment`, `office`, `notes`, `status`, `created_at`, `updated_at`, `created_by`) VALUES
(28, 'Monitor', 44, 0, 44, 0, 0, 0, '2026-01-08', '2026-02-16', '', 'Camerino', '', 'Available', '2026-02-16 10:49:44', '2026-02-16 10:49:44', 2),
(29, 'Keyboard', 31, 0, 24, 0, 7, 0, '2026-01-08', '2026-02-16', '', 'Camerino', '', 'Available', '2026-02-16 10:50:59', '2026-02-16 10:50:59', 2),
(30, 'Monitor', 30, 0, 29, 1, 0, 0, '2025-12-04', '2026-02-16', '', 'Guevarra', '', 'Available', '2026-02-16 10:54:54', '2026-02-16 10:54:54', 2),
(31, 'Keyboard', 32, 12, 20, 0, 0, 0, '2026-02-16', '2026-02-16', '', 'Guevarra', '(16) wired 10 available (6) wireless (rapoo 2 available 4 used) ', 'Available', '2026-02-16 10:54:54', '2026-02-16 10:54:54', 2),
(32, 'Mouse', 35, 0, 33, 0, 2, 0, '2026-01-08', '2026-02-16', '', 'Camerino', '', 'Available', '2026-02-16 11:01:42', '2026-02-16 11:01:42', 2),
(33, 'Mouse', 36, 10, 24, 2, 0, 0, '2025-12-04', '2026-02-16', '', 'Guevarra', '', 'Available', '2026-02-16 11:03:15', '2026-02-16 11:03:15', 2),
(34, 'Headset', 58, 0, 45, 5, 8, 0, '2026-02-17', '2026-02-17', '', 'Camerino', '', 'Available', '2026-02-17 00:26:10', '2026-02-17 00:26:10', 3),
(35, 'Web Cam', 33, 0, 28, 0, 5, 0, '2026-02-17', '2026-02-18', '', 'Camerino', '', 'Available', '2026-02-17 19:17:31', '2026-02-17 19:17:31', 2),
(36, 'HDMI', 42, 0, 40, 0, 2, 0, '2026-02-17', '2026-02-18', '', 'Camerino', '', 'Available', '2026-02-17 19:17:55', '2026-02-17 19:17:55', 2),
(37, 'VGA', 21, 0, 0, 0, 21, 0, '2026-02-17', '2026-02-18', '', 'Camerino', '', 'Available', '2026-02-17 19:24:20', '2026-02-17 19:24:20', 2),
(38, 'Switch 16 ports', 3, 0, 3, 0, 0, 0, '2026-02-17', '2026-02-18', '', 'Camerino', '', 'Available', '2026-02-17 19:24:20', '2026-02-17 19:24:20', 2),
(39, 'Switch 4 ports', 7, 0, 7, 0, 0, 0, '2026-02-17', '2026-02-18', '', 'Camerino', '', 'Available', '2026-02-17 19:24:20', '2026-02-17 19:24:20', 2),
(40, 'HDD', 1, 0, 0, 0, 1, 0, '2026-02-17', '2026-02-18', '', 'Camerino', '', 'Available', '2026-02-17 19:24:20', '2026-02-17 19:24:20', 2),
(41, 'SSD', 0, 0, 0, 0, 0, 0, '2026-02-17', '2026-02-18', '', 'Camerino', '', 'Available', '2026-02-17 19:25:15', '2026-02-17 19:25:15', 2),
(42, 'RAM', 1, 0, 0, 0, 1, 0, '2026-02-17', '2026-02-18', '', 'Camerino', '', 'Available', '2026-02-17 19:25:36', '2026-02-17 19:25:36', 2);

-- --------------------------------------------------------

--
-- Table structure for table `headset_brands`
--

CREATE TABLE `headset_brands` (
  `id` int(11) NOT NULL,
  `brand_name` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `headset_brands`
--

INSERT INTO `headset_brands` (`id`, `brand_name`, `created_at`) VALUES
(1, 'Jabra', '2026-02-15 10:08:28'),
(2, 'MPOW', '2026-02-17 00:28:04'),
(3, 'Creative', '2026-02-17 18:29:19'),
(4, 'Logitech', '2026-02-17 18:29:26'),
(5, 'Self-provide', '2026-02-17 18:29:43');

-- --------------------------------------------------------

--
-- Table structure for table `headset_checks`
--

CREATE TABLE `headset_checks` (
  `id` int(11) NOT NULL,
  `headset_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `check_date` date NOT NULL,
  `condition_status` enum('New','Old','2nd hand','3rd hand') NOT NULL,
  `status` enum('Used','Not Used','Free') NOT NULL,
  `remarks` text DEFAULT NULL,
  `checked_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `headset_checks`
--

INSERT INTO `headset_checks` (`id`, `headset_id`, `user_id`, `check_date`, `condition_status`, `status`, `remarks`, `checked_by`, `created_at`) VALUES
(2, 5, 8, '2026-02-15', 'Old', 'Used', '', 2, '2026-02-18 01:15:07'),
(5, 5, 8, '2026-03-09', 'Old', 'Used', '', 2, '2026-03-09 22:52:16'),
(6, 6, 15, '2026-03-09', 'New', 'Used', '', 2, '2026-03-09 22:52:16');

-- --------------------------------------------------------

--
-- Table structure for table `headset_documents`
--

CREATE TABLE `headset_documents` (
  `id` int(11) NOT NULL,
  `headset_id` int(11) NOT NULL COMMENT 'FK to headset_inventory.id',
  `file_name` varchar(255) NOT NULL COMMENT 'Original uploaded filename',
  `stored_name` varchar(255) NOT NULL COMMENT 'Unique filename on server',
  `file_path` varchar(500) NOT NULL COMMENT 'Relative path from project root',
  `file_size` int(11) NOT NULL DEFAULT 0 COMMENT 'Size in bytes',
  `uploaded_by` int(11) DEFAULT NULL COMMENT 'User ID who uploaded',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='PDF documents attached to headset_inventory records (max 5 per headset)';

--
-- Dumping data for table `headset_documents`
--

INSERT INTO `headset_documents` (`id`, `headset_id`, `file_name`, `stored_name`, `file_path`, `file_size`, `uploaded_by`, `created_at`) VALUES
(9, 5, 'Combo.LetterAndSchedule.RoutineInterview.2ndTermSY2025-2026.pdf', 'Combo_LetterAndSchedule_RoutineInterview_2ndTermSY2025-2026_699c5c6ebcc7b.pdf', 'assets/uploads/headset_documents/5/Combo_LetterAndSchedule_RoutineInterview_2ndTermSY2025-2026_699c5c6ebcc7b.pdf', 306026, 3, '2026-02-23 13:55:58');

-- --------------------------------------------------------

--
-- Table structure for table `headset_inventory`
--

CREATE TABLE `headset_inventory` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `serial_number` varchar(100) NOT NULL,
  `brand` enum('Jabra','MPOW','Creative','Logitech','Self Provide') NOT NULL,
  `condition_status` enum('New','Old','2nd hand','3rd hand') NOT NULL,
  `status` enum('Used','Not Used','Free','Defective') NOT NULL DEFAULT 'Free',
  `date_received` date NOT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `defect_status` varchar(50) DEFAULT NULL,
  `defect_notes` text DEFAULT NULL,
  `borrowed_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `headset_inventory`
--

INSERT INTO `headset_inventory` (`id`, `user_id`, `serial_number`, `brand`, `condition_status`, `status`, `date_received`, `notes`, `created_at`, `updated_at`, `defect_status`, `defect_notes`, `borrowed_by`) VALUES
(5, 8, '00293287730', 'Jabra', 'Old', 'Used', '2024-08-20', '', '2026-02-18 00:24:30', '2026-02-23 10:53:03', NULL, NULL, NULL),
(6, 15, '0029623977', 'Jabra', 'New', 'Used', '2026-02-18', '', '2026-02-23 14:08:10', '2026-02-23 14:08:10', NULL, NULL, NULL),
(7, NULL, '121444324323', 'Jabra', 'New', 'Free', '2026-03-10', '', '2026-03-10 13:08:36', '2026-03-10 13:08:36', NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `laptop_brands`
--

CREATE TABLE `laptop_brands` (
  `id` int(11) NOT NULL,
  `brand_name` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `laptop_brands`
--

INSERT INTO `laptop_brands` (`id`, `brand_name`, `created_at`) VALUES
(1, 'Lenovo Thinkpad T495s', '2026-02-15 09:47:42'),
(2, 'Lenovo Thinkpad L590', '2026-02-15 09:47:55'),
(3, 'Hp Elitebook 840 G7', '2026-02-15 09:48:03'),
(4, 'Lenovo Thinkpad L15', '2026-02-15 09:48:11'),
(5, 'Lenovo Thinkpad T14', '2026-02-15 09:48:17'),
(6, 'Hp Elitebook 840 G8', '2026-02-15 09:48:27'),
(7, 'Hp Elitebook 840 G5', '2026-02-15 09:48:35');

-- --------------------------------------------------------

--
-- Table structure for table `laptop_documents`
--

CREATE TABLE `laptop_documents` (
  `id` int(11) NOT NULL,
  `laptop_id` int(11) NOT NULL COMMENT 'FK to laptop_inventory.id',
  `file_name` varchar(255) NOT NULL COMMENT 'Original uploaded filename',
  `stored_name` varchar(255) NOT NULL COMMENT 'Unique filename on server',
  `file_path` varchar(500) NOT NULL COMMENT 'Relative path from project root',
  `file_size` int(11) NOT NULL DEFAULT 0 COMMENT 'Size in bytes',
  `uploaded_by` int(11) DEFAULT NULL COMMENT 'User ID who uploaded',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='PDF documents attached to laptop_inventory records (max 5 per laptop)';

-- --------------------------------------------------------

--
-- Table structure for table `laptop_history`
--

CREATE TABLE `laptop_history` (
  `id` int(11) NOT NULL,
  `laptop_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `action` enum('Issued','Returned','Maintenance','Transferred') NOT NULL,
  `date` date NOT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `laptop_history`
--

INSERT INTO `laptop_history` (`id`, `laptop_id`, `user_id`, `action`, `date`, `notes`, `created_at`) VALUES
(11, 10, 3, 'Issued', '2026-02-18', 'Laptop issued', '2026-02-18 01:21:06');

-- --------------------------------------------------------

--
-- Table structure for table `laptop_inventory`
--

CREATE TABLE `laptop_inventory` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `laptop_name` varchar(100) NOT NULL,
  `laptop_serial` varchar(100) NOT NULL,
  `laptop_number` varchar(50) NOT NULL,
  `laptop_password` varchar(255) DEFAULT NULL,
  `charger_brand` varchar(50) NOT NULL,
  `charger_model` varchar(100) DEFAULT NULL,
  `charger_serial` varchar(100) NOT NULL,
  `charger_number` varchar(50) NOT NULL,
  `date_issued` date NOT NULL,
  `notes` text DEFAULT NULL,
  `office` enum('Camerino','Guevarra') NOT NULL DEFAULT 'Camerino',
  `status` enum('Active','Returned','Maintenance','Lost') NOT NULL DEFAULT 'Active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `acceptor_name` varchar(100) DEFAULT NULL,
  `date_returned` date DEFAULT NULL,
  `borrowed_item` enum('Laptop','Charger','Both') DEFAULT NULL,
  `borrowed_by` int(11) DEFAULT NULL,
  `date_borrowed` date DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `laptop_inventory`
--

INSERT INTO `laptop_inventory` (`id`, `user_id`, `laptop_name`, `laptop_serial`, `laptop_number`, `laptop_password`, `charger_brand`, `charger_model`, `charger_serial`, `charger_number`, `date_issued`, `notes`, `office`, `status`, `created_at`, `updated_at`, `acceptor_name`, `date_returned`, `borrowed_item`, `borrowed_by`, `date_borrowed`) VALUES
(10, 3, 'Lenovo Thinkpad T495s', '123456', '123456', NULL, '', NULL, '123456', '123456', '2026-02-18', 'Hybrid', 'Camerino', 'Active', '2026-02-18 01:21:06', '2026-02-18 01:21:06', NULL, NULL, NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `leave_balances`
--

CREATE TABLE `leave_balances` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `year` year(4) NOT NULL,
  `total_days` int(11) NOT NULL DEFAULT 19,
  `used_days` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `leave_balances`
--

INSERT INTO `leave_balances` (`id`, `user_id`, `year`, `total_days`, `used_days`) VALUES
(1, 2, 2026, 19, 0);

-- --------------------------------------------------------

--
-- Table structure for table `leave_requests`
--

CREATE TABLE `leave_requests` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `leave_type` enum('Vacation Leave','Birthday Leave','Sick Leave','Emergency Leave') NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `days` int(11) NOT NULL DEFAULT 1,
  `reason` text DEFAULT NULL,
  `med_cert` tinyint(1) NOT NULL DEFAULT 0,
  `med_cert_file` varchar(255) DEFAULT NULL,
  `status` enum('Pending','Approved','Declined','Cancelled') NOT NULL DEFAULT 'Pending',
  `admin_notes` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `type` varchar(50) NOT NULL DEFAULT 'info',
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `icon` varchar(50) NOT NULL DEFAULT 'fa-bell',
  `color` varchar(30) NOT NULL DEFAULT 'blue',
  `link` varchar(500) DEFAULT NULL,
  `ref_id` int(11) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`id`, `user_id`, `type`, `title`, `message`, `icon`, `color`, `link`, `ref_id`, `is_read`, `created_at`) VALUES
(1, 3, 'pto_approved', 'Leave Request Approved', 'Your Birthday Leave (1 day) from 2026-03-09 to 2026-03-09 was Approved.', 'fa-check-circle', 'emerald', '?view=pto', 2, 0, '2026-03-09 04:15:40');

-- --------------------------------------------------------

--
-- Table structure for table `pc_checks`
--

CREATE TABLE `pc_checks` (
  `id` int(11) NOT NULL,
  `pc_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `check_date` date NOT NULL,
  `condition_status` enum('Used','Available','Defective') NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `checked_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `pc_cpu_brands`
--

CREATE TABLE `pc_cpu_brands` (
  `id` int(11) NOT NULL,
  `brand_name` varchar(100) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pc_cpu_brands`
--

INSERT INTO `pc_cpu_brands` (`id`, `brand_name`, `created_at`) VALUES
(1, 'Ryzen 5 5600G', '2026-02-15 17:42:26'),
(2, 'i5 12400', '2026-02-15 17:42:33'),
(3, 'Ryzen 5 3500', '2026-02-15 17:42:48'),
(4, 'i3 3240', '2026-02-15 17:43:02'),
(5, 'i3 3220', '2026-02-15 17:43:07'),
(6, 'i3 3210', '2026-02-15 17:43:13'),
(7, 'i3-3225', '2026-02-15 17:43:23'),
(8, 'i5-4590', '2026-02-15 17:43:42');

-- --------------------------------------------------------

--
-- Table structure for table `pc_documents`
--

CREATE TABLE `pc_documents` (
  `id` int(11) NOT NULL,
  `pc_id` int(11) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `stored_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` int(11) NOT NULL,
  `uploaded_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `pc_inventory`
--

CREATE TABLE `pc_inventory` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `pc_number` varchar(50) NOT NULL,
  `pc_cpu` varchar(255) NOT NULL,
  `pc_ram` varchar(100) NOT NULL,
  `pc_mobo` varchar(255) NOT NULL,
  `condition_status` enum('Used','Available','Defective') DEFAULT 'Available',
  `ip_address` varchar(45) DEFAULT NULL,
  `date_received` date NOT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pc_inventory`
--

INSERT INTO `pc_inventory` (`id`, `user_id`, `pc_number`, `pc_cpu`, `pc_ram`, `pc_mobo`, `condition_status`, `ip_address`, `date_received`, `notes`, `created_at`, `updated_at`) VALUES
(2, 8, '002', 'Ryzen 5 3500', '16GB', 'B450M PRO-VDH MAX', 'Used', '192.168.1.201', '2026-02-23', '', '2026-02-22 19:36:31', '2026-02-22 19:36:31');

-- --------------------------------------------------------

--
-- Table structure for table `pc_mobo_brands`
--

CREATE TABLE `pc_mobo_brands` (
  `id` int(11) NOT NULL,
  `brand_name` varchar(100) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pc_mobo_brands`
--

INSERT INTO `pc_mobo_brands` (`id`, `brand_name`, `created_at`) VALUES
(1, 'Gigabyte B450M DS3H V2', '2026-02-15 17:44:43'),
(2, 'Gigabyte H610M K DDR4', '2026-02-15 17:44:48'),
(3, 'Intel H61', '2026-02-15 17:44:54'),
(4, 'B450M PRO-VDH MAX', '2026-02-15 17:45:00'),
(5, 'HP EliteDesk 800 G1 SFF', '2026-02-15 17:45:16');

-- --------------------------------------------------------

--
-- Table structure for table `pto_balance`
--

CREATE TABLE `pto_balance` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `year` int(4) NOT NULL,
  `total_days` int(11) NOT NULL DEFAULT 19,
  `used_days` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pto_balance`
--

INSERT INTO `pto_balance` (`id`, `user_id`, `year`, `total_days`, `used_days`) VALUES
(1, 2, 2026, 19, 2),
(43, 3, 2026, 19, 1),
(59, 11, 2026, 19, 0),
(177, 7, 2026, 19, 0),
(450, 16, 0, 19, 0),
(451, 16, 2026, 19, 0),
(559, 17, 2026, 19, 0),
(1114, 9, 2026, 19, 0),
(1117, 12, 2026, 19, 0),
(1275, 3, 2025, 19, 0),
(1362, 4, 2026, 19, 0),
(1398, 10, 2026, 19, 0),
(1433, 2, 2025, 19, 0);

-- --------------------------------------------------------

--
-- Table structure for table `pto_notifications`
--

CREATE TABLE `pto_notifications` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `pto_request_id` int(11) NOT NULL,
  `seen` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pto_notifications`
--

INSERT INTO `pto_notifications` (`id`, `user_id`, `pto_request_id`, `seen`, `created_at`) VALUES
(1, 2, 1, 0, '2026-03-09 04:51:46'),
(5, 3, 3, 1, '2026-03-09 04:52:08');

-- --------------------------------------------------------

--
-- Table structure for table `pto_requests`
--

CREATE TABLE `pto_requests` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `leave_type` enum('Vacation Leave','Birthday Leave','Sick Leave','Emergency Leave') NOT NULL DEFAULT 'Vacation Leave',
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `days_count` int(11) NOT NULL DEFAULT 1,
  `reason` text DEFAULT NULL,
  `med_cert` tinyint(1) NOT NULL DEFAULT 0,
  `med_cert_path` varchar(500) DEFAULT NULL,
  `auto_approved` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('Pending','Approved','Declined','Cancelled') NOT NULL DEFAULT 'Pending',
  `admin_note` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `pto_requests`
--

INSERT INTO `pto_requests` (`id`, `user_id`, `leave_type`, `start_date`, `end_date`, `days_count`, `reason`, `med_cert`, `med_cert_path`, `auto_approved`, `status`, `admin_note`, `reviewed_by`, `reviewed_at`, `created_at`, `updated_at`) VALUES
(1, 2, 'Sick Leave', '2026-03-06', '2026-03-09', 2, 'Coughing', 1, 'uploads/med_certs/medcert_69aa41812b22d_1772765569.pdf', 1, 'Approved', NULL, 2, '2026-03-06 10:52:49', '2026-03-06 02:52:49', '2026-03-06 02:52:49'),
(3, 3, 'Vacation Leave', '2026-03-09', '2026-03-09', 1, '', 0, NULL, 0, 'Approved', '', 2, '2026-03-09 12:52:01', '2026-03-09 04:20:47', '2026-03-09 04:52:01'),
(4, 17, 'Birthday Leave', '2026-03-09', '2026-03-09', 1, 'birthday ni TL Josh, di ako invited', 0, NULL, 0, 'Pending', NULL, NULL, NULL, '2026-03-09 15:00:50', '2026-03-09 15:00:50');

-- --------------------------------------------------------

--
-- Table structure for table `sick_leaves`
--

CREATE TABLE `sick_leaves` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `leave_date` date NOT NULL,
  `days` int(11) NOT NULL DEFAULT 1,
  `reason` text DEFAULT NULL,
  `status` enum('Approved','Pending','Rejected') NOT NULL DEFAULT 'Pending',
  `approved_by` int(11) DEFAULT NULL,
  `admin_note` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `employee_number` varchar(7) DEFAULT NULL,
  `email` varchar(100) NOT NULL,
  `gmail` varchar(255) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `first_name` varchar(50) NOT NULL,
  `middle_name` varchar(50) DEFAULT NULL,
  `last_name` varchar(50) NOT NULL,
  `profile_image` varchar(255) DEFAULT NULL,
  `sidebar_bg_color` varchar(7) DEFAULT '#ffffff',
  `sidebar_text_color` varchar(7) DEFAULT '#374151',
  `sidebar_active_bg` varchar(7) DEFAULT '#e8f5e9',
  `sidebar_active_text` varchar(7) DEFAULT '#1e7b4b',
  `role` enum('IT Admin','IT Support','Team Leader','Virtual Assistant','Human Resources','Payroll') NOT NULL,
  `office` enum('Camerino','Guevarra') NOT NULL DEFAULT 'Camerino',
  `team_leader_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `dashboard_style` varchar(10) DEFAULT 'box',
  `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  `wave` tinyint(1) DEFAULT NULL,
  `can_edit_users` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = can add/edit/archive users in Registration.php',
  `can_view_webmail` tinyint(1) NOT NULL DEFAULT 0,
  `can_edit_webmail` tinyint(1) NOT NULL DEFAULT 0,
  `can_view_team_mgmt` tinyint(1) NOT NULL DEFAULT 0,
  `can_edit_team_mgmt` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `employee_number`, `email`, `gmail`, `password`, `first_name`, `middle_name`, `last_name`, `profile_image`, `sidebar_bg_color`, `sidebar_text_color`, `sidebar_active_bg`, `sidebar_active_text`, `role`, `office`, `team_leader_id`, `created_at`, `updated_at`, `dashboard_style`, `is_archived`, `wave`, `can_edit_users`, `can_view_webmail`, `can_edit_webmail`, `can_view_team_mgmt`, `can_edit_team_mgmt`) VALUES
(2, NULL, 'jaco@archerscontactsolutions.com', NULL, '$2a$12$1EKKH2CbwQxLIImFUr9xpejKNb9Hv6VHeGCEx82xjKpG6OBWel58.', 'John Carlo', '', 'de Guzman', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'IT Admin', 'Camerino', NULL, '2026-02-14 18:47:49', '2026-03-09 22:45:01', 'box', 0, NULL, 1, 1, 1, 1, 1),
(3, '2026001', 'Martillos.john@archerscontactsolutions.com', 'martillosjohn@gmail.com', '$2y$10$viSVYszF2kbn/9LclJ2EcO1EVmG95QZifrdZlS2hqzAT/rHOlGjQu', 'John', '', 'Martillos', 'assets/uploads/profiles/profile_3_1771183869.png', '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'IT Support', 'Camerino', NULL, '2026-02-15 14:44:46', '2026-03-23 19:10:49', 'table', 0, NULL, 1, 1, 1, 1, 0),
(4, NULL, 'Samson.bench@archerscontactsolutions.com', NULL, '$2y$10$DV7j4mGG/bNb.DRCgOkZ0eNK5FWJqtM2onYOXGTJw739MFnbUQtJi', 'Bench', '', 'Samson', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'IT Support', 'Camerino', NULL, '2026-02-15 14:45:32', '2026-03-10 16:56:10', 'box', 0, NULL, 1, 1, 1, 1, 0),
(5, NULL, 'zenard@archerscontactsolutions.com', NULL, '$2y$10$RZ0a4q9pdMhYBg6Pbk8WOOORmnaB6lZsvEGSXjL4e9C5eIoeDv0F.', 'Zenard', '', 'Solivio', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Virtual Assistant', 'Guevarra', NULL, '2026-02-15 17:41:43', '2026-02-23 23:49:42', 'box', 0, 7, 0, 0, 0, 0, 0),
(6, NULL, 'justin@archerscontactsolutions.com', NULL, '$2y$10$Ui5MSjaK0s7JijJjnFSY4O15OK5P0oXCvkRYeqC3oZ.Cvv9V0cg6G', 'Justin', '', 'Padios', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'IT Support', 'Camerino', NULL, '2026-02-17 00:37:35', '2026-03-10 16:56:09', 'box', 0, NULL, 1, 0, 0, 1, 0),
(7, NULL, 'Aquino.Xeilorhx@archerscontactsolutions.com', '', '$2y$10$1TxFxm4sUOsrB9kpWFim3uymd6kNMxBFkewYfhR0CYNB.orjskDqW', 'Xeilorhx', '', 'Aquino', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Virtual Assistant', 'Camerino', 11, '2026-02-17 01:30:54', '2026-03-09 05:29:45', 'box', 0, 20, 0, 0, 0, 0, 0),
(8, NULL, 'arianne@archerscontactsolutions.com', NULL, '$2y$10$J0RaplQU87aP8wXKEtFY7uQBvNcBjH7uiHRjGqyhQOHRXWZcF1KIa', 'Arriane', '', 'Almonte', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Virtual Assistant', 'Camerino', 11, '2026-02-17 01:30:54', '2026-02-24 00:11:14', 'box', 1, 4, 0, 0, 0, 0, 0),
(9, NULL, 'elmira@archerscontactsolutions.com', NULL, '$2y$10$PfTFpMUpsetZNeOAhm/iLeipvxT45GHhIsk5uIeU8C6DVq6hLjmI2', 'Elmira', '', 'Bontia', NULL, '#ffffff', '#1e3a8a', '#dbeafe', '#1e40af', 'Virtual Assistant', 'Guevarra', NULL, '2026-02-17 01:30:54', '2026-02-23 02:29:18', 'box', 0, 2, 0, 0, 0, 0, 0),
(10, NULL, 'Aoki.shou@archerscontactsolutions.com', '', '$2y$10$2Smtx3tmFopsp1RP4QarH.Z6xLowHSxPYScEC20ycuiJ0gJ.nx8aa', 'Shou', '', 'Aoki', NULL, '#ffffff', '#1e3a8a', '#dbeafe', '#1e40af', 'Virtual Assistant', 'Guevarra', NULL, '2026-02-17 01:30:54', '2026-03-09 17:26:16', 'box', 0, 18, 0, 0, 0, 0, 0),
(11, NULL, 'eric@archerscontactsolutions.com', NULL, '$2y$10$X1puBt8nyeb3Holhwhr58Ouy5pl6VQ0KO1wUzL/u3zwcvrNqSEQ5m', 'Eric', '', 'Falcunitin', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Team Leader', 'Camerino', NULL, '2026-02-17 02:04:38', '2026-02-23 02:03:29', 'box', 0, NULL, 0, 0, 0, 0, 0),
(12, NULL, 'michael@archerscontactsolutions.com', NULL, '$2y$10$LFvv6OL6kkfCBuae9zMet.HJc.Gqd5YlXVH5eOL14e0vvTeR8uTXO', 'Michael', '', 'Avila', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Team Leader', 'Camerino', NULL, '2026-02-23 02:06:26', '2026-02-23 02:06:26', 'box', 0, NULL, 0, 0, 0, 0, 0),
(13, NULL, 'archel@archerscontactsolutions.com', NULL, '$2y$10$uAlEX0bR2v3Q2MKPMTXExeTUfIMBiqla.0k1m4mNM3PNig4Zkib4y', 'Archel', '', 'Cabiquez', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Team Leader', 'Guevarra', NULL, '2026-02-23 02:07:15', '2026-02-23 02:07:15', 'box', 0, NULL, 0, 0, 0, 0, 0),
(14, NULL, 'josh@archerscontactsolutions.com', NULL, '$2y$10$mjcclzs8BHO/erQgG/HUa.S9MybzFZPS82VanfkUWGh0qeXegxs22', 'Josh', '', 'Lobenaria', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Team Leader', 'Guevarra', NULL, '2026-02-23 02:07:48', '2026-02-23 02:07:48', 'box', 0, NULL, 0, 0, 0, 0, 0),
(15, NULL, 'DelaCruz.kurt@archerscontactsolutions.com', NULL, '$2y$10$4eBzz/Rq2tLoG4jdJEYlWepn2A/2E4uBS0N9VXe54EYRq.pJaTYT.', 'Kurt', '', 'Dela Cruz', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Virtual Assistant', 'Camerino', NULL, '2026-02-23 14:07:08', '2026-02-23 14:07:08', 'box', 0, 15, 0, 0, 0, 0, 0),
(16, NULL, 'gelle@archerscontactsolutions.com', '', '$2y$10$cj1Ac9aSMuAr/Qs2fC8snO2yC1Rol3XI4aYDwNxtp6ggLlWhXSVoG', 'Gelle Joy', '', 'Salas', NULL, '#1f2937', '#e5e7eb', '#374151', '#60a5fa', 'Human Resources', 'Camerino', NULL, '2026-02-28 19:28:30', '2026-02-28 19:40:43', 'box', 0, NULL, 0, 0, 0, 0, 0),
(17, '2024124', 'christine@archerscontactsolutions.com', '', '$2y$10$xWT1Y5zCvjluT3mdEgQ52Ob.lZsGF81vl0abTHSdfiNe5XBZjBpZ2', 'Christine Joy', '', 'Dayag', NULL, '#ffffff', '#374151', '#e8f5e9', '#1e7b4b', 'Payroll', 'Camerino', NULL, '2026-03-08 00:17:12', '2026-04-17 20:59:46', 'box', 0, NULL, 0, 0, 0, 0, 0);

-- --------------------------------------------------------

--
-- Table structure for table `va_documents`
--

CREATE TABLE `va_documents` (
  `id` int(11) NOT NULL,
  `va_user_id` int(11) NOT NULL,
  `uploaded_by` int(11) NOT NULL,
  `doc_type` varchar(100) NOT NULL DEFAULT 'General',
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` int(11) NOT NULL DEFAULT 0,
  `file_mime` varchar(100) NOT NULL DEFAULT 'application/octet-stream',
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `va_doc_types`
--

CREATE TABLE `va_doc_types` (
  `id` int(11) NOT NULL,
  `type_name` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `va_doc_types`
--

INSERT INTO `va_doc_types` (`id`, `type_name`, `sort_order`, `created_at`) VALUES
(3, 'Resume / CV', 3, '2026-03-01 04:46:19'),
(4, 'Resume', 0, '2026-03-08 05:37:50');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `admin_webmail`
--
ALTER TABLE `admin_webmail`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- Indexes for table `announcements`
--
ALTER TABLE `announcements`
  ADD PRIMARY KEY (`id`),
  ADD KEY `created_by` (`created_by`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_is_active` (`is_active`),
  ADD KEY `idx_priority` (`priority`),
  ADD KEY `idx_announcements_active` (`is_active`,`created_at`);

--
-- Indexes for table `announcement_attachments`
--
ALTER TABLE `announcement_attachments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `announcement_id` (`announcement_id`);

--
-- Indexes for table `announcement_recipients`
--
ALTER TABLE `announcement_recipients`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_announcement_user` (`announcement_id`,`user_id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `idx_is_read` (`is_read`),
  ADD KEY `idx_announcement_user` (`announcement_id`,`user_id`),
  ADD KEY `idx_recipients_unread` (`user_id`,`is_read`);

--
-- Indexes for table `attendance_records`
--
ALTER TABLE `attendance_records`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_user_date` (`user_id`,`work_date`);

--
-- Indexes for table `equipment_history`
--
ALTER TABLE `equipment_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `changed_by` (`changed_by`),
  ADD KEY `idx_equipment_id` (`equipment_id`),
  ADD KEY `idx_changed_at` (`changed_at`);

--
-- Indexes for table `equipment_inventory`
--
ALTER TABLE `equipment_inventory`
  ADD PRIMARY KEY (`id`),
  ADD KEY `created_by` (`created_by`),
  ADD KEY `idx_equipment_name` (`equipment_name`),
  ADD KEY `idx_date_inventory` (`date_of_inventory`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_office` (`office`),
  ADD KEY `idx_quantity_available` (`quantity_available`),
  ADD KEY `idx_quantity_in_use` (`quantity_in_use`),
  ADD KEY `idx_quantity_defective` (`quantity_defective`),
  ADD KEY `idx_quantity_in_pedestal` (`quantity_in_pedestal`),
  ADD KEY `idx_quantity_not_used` (`quantity_not_used`);

--
-- Indexes for table `headset_brands`
--
ALTER TABLE `headset_brands`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `brand_name` (`brand_name`);

--
-- Indexes for table `headset_checks`
--
ALTER TABLE `headset_checks`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_daily_check` (`headset_id`,`check_date`),
  ADD KEY `checked_by` (`checked_by`),
  ADD KEY `idx_checks_date` (`check_date`),
  ADD KEY `idx_checks_headset` (`headset_id`),
  ADD KEY `idx_checks_user` (`user_id`);

--
-- Indexes for table `headset_documents`
--
ALTER TABLE `headset_documents`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_headset_id` (`headset_id`),
  ADD KEY `idx_headset_created` (`headset_id`,`created_at`);

--
-- Indexes for table `headset_inventory`
--
ALTER TABLE `headset_inventory`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `serial_number` (`serial_number`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `idx_headset_status` (`status`),
  ADD KEY `idx_headset_brand` (`brand`),
  ADD KEY `idx_headset_serial` (`serial_number`);

--
-- Indexes for table `laptop_brands`
--
ALTER TABLE `laptop_brands`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `brand_name` (`brand_name`);

--
-- Indexes for table `laptop_documents`
--
ALTER TABLE `laptop_documents`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_laptop_id` (`laptop_id`),
  ADD KEY `idx_laptop_created` (`laptop_id`,`created_at`),
  ADD KEY `fk_laptop_documents_uploader` (`uploaded_by`);

--
-- Indexes for table `laptop_history`
--
ALTER TABLE `laptop_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `idx_laptop_history_date` (`date`),
  ADD KEY `idx_laptop_history_laptop` (`laptop_id`);

--
-- Indexes for table `laptop_inventory`
--
ALTER TABLE `laptop_inventory`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `laptop_serial` (`laptop_serial`),
  ADD UNIQUE KEY `charger_serial` (`charger_serial`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `idx_laptop_office` (`office`),
  ADD KEY `idx_laptop_status` (`status`),
  ADD KEY `idx_laptop_serial` (`laptop_serial`),
  ADD KEY `idx_charger_serial` (`charger_serial`);

--
-- Indexes for table `leave_balances`
--
ALTER TABLE `leave_balances`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_user_year` (`user_id`,`year`);

--
-- Indexes for table `leave_requests`
--
ALTER TABLE `leave_requests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_dates` (`start_date`,`end_date`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_read` (`user_id`,`is_read`);

--
-- Indexes for table `pc_checks`
--
ALTER TABLE `pc_checks`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_pc_check` (`pc_id`,`check_date`),
  ADD KEY `user_id` (`user_id`),
  ADD KEY `checked_by` (`checked_by`);

--
-- Indexes for table `pc_cpu_brands`
--
ALTER TABLE `pc_cpu_brands`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `brand_name` (`brand_name`);

--
-- Indexes for table `pc_documents`
--
ALTER TABLE `pc_documents`
  ADD PRIMARY KEY (`id`),
  ADD KEY `pc_id` (`pc_id`),
  ADD KEY `pc_documents_ibfk_2` (`uploaded_by`);

--
-- Indexes for table `pc_inventory`
--
ALTER TABLE `pc_inventory`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `pc_number` (`pc_number`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `pc_mobo_brands`
--
ALTER TABLE `pc_mobo_brands`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `brand_name` (`brand_name`);

--
-- Indexes for table `pto_balance`
--
ALTER TABLE `pto_balance`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_user_year` (`user_id`,`year`);

--
-- Indexes for table `pto_notifications`
--
ALTER TABLE `pto_notifications`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_user_pto` (`user_id`,`pto_request_id`);

--
-- Indexes for table `pto_requests`
--
ALTER TABLE `pto_requests`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `sick_leaves`
--
ALTER TABLE `sick_leaves`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`),
  ADD UNIQUE KEY `employee_number` (`employee_number`),
  ADD KEY `idx_user_email` (`email`),
  ADD KEY `idx_user_role` (`role`),
  ADD KEY `idx_user_office` (`office`),
  ADD KEY `team_leader_id` (`team_leader_id`);

--
-- Indexes for table `va_documents`
--
ALTER TABLE `va_documents`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_va` (`va_user_id`),
  ADD KEY `idx_uploader` (`uploaded_by`);

--
-- Indexes for table `va_doc_types`
--
ALTER TABLE `va_doc_types`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `type_name` (`type_name`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `admin_webmail`
--
ALTER TABLE `admin_webmail`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `announcements`
--
ALTER TABLE `announcements`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `announcement_attachments`
--
ALTER TABLE `announcement_attachments`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `announcement_recipients`
--
ALTER TABLE `announcement_recipients`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=60;

--
-- AUTO_INCREMENT for table `attendance_records`
--
ALTER TABLE `attendance_records`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=61;

--
-- AUTO_INCREMENT for table `equipment_history`
--
ALTER TABLE `equipment_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=72;

--
-- AUTO_INCREMENT for table `equipment_inventory`
--
ALTER TABLE `equipment_inventory`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=43;

--
-- AUTO_INCREMENT for table `headset_brands`
--
ALTER TABLE `headset_brands`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `headset_checks`
--
ALTER TABLE `headset_checks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `headset_documents`
--
ALTER TABLE `headset_documents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `headset_inventory`
--
ALTER TABLE `headset_inventory`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `laptop_brands`
--
ALTER TABLE `laptop_brands`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `laptop_documents`
--
ALTER TABLE `laptop_documents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `laptop_history`
--
ALTER TABLE `laptop_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `laptop_inventory`
--
ALTER TABLE `laptop_inventory`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `leave_balances`
--
ALTER TABLE `leave_balances`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `leave_requests`
--
ALTER TABLE `leave_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `pc_checks`
--
ALTER TABLE `pc_checks`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `pc_cpu_brands`
--
ALTER TABLE `pc_cpu_brands`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `pc_documents`
--
ALTER TABLE `pc_documents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `pc_inventory`
--
ALTER TABLE `pc_inventory`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `pc_mobo_brands`
--
ALTER TABLE `pc_mobo_brands`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `pto_balance`
--
ALTER TABLE `pto_balance`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1644;

--
-- AUTO_INCREMENT for table `pto_notifications`
--
ALTER TABLE `pto_notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `pto_requests`
--
ALTER TABLE `pto_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `sick_leaves`
--
ALTER TABLE `sick_leaves`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=18;

--
-- AUTO_INCREMENT for table `va_documents`
--
ALTER TABLE `va_documents`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `va_doc_types`
--
ALTER TABLE `va_doc_types`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=148;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `announcements`
--
ALTER TABLE `announcements`
  ADD CONSTRAINT `announcements_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `announcement_attachments`
--
ALTER TABLE `announcement_attachments`
  ADD CONSTRAINT `announcement_attachments_ibfk_1` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `announcement_recipients`
--
ALTER TABLE `announcement_recipients`
  ADD CONSTRAINT `announcement_recipients_ibfk_1` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `announcement_recipients_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `equipment_history`
--
ALTER TABLE `equipment_history`
  ADD CONSTRAINT `equipment_history_ibfk_1` FOREIGN KEY (`equipment_id`) REFERENCES `equipment_inventory` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `equipment_history_ibfk_2` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `equipment_inventory`
--
ALTER TABLE `equipment_inventory`
  ADD CONSTRAINT `equipment_inventory_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `headset_checks`
--
ALTER TABLE `headset_checks`
  ADD CONSTRAINT `headset_checks_ibfk_1` FOREIGN KEY (`headset_id`) REFERENCES `headset_inventory` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `headset_checks_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `headset_checks_ibfk_3` FOREIGN KEY (`checked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `headset_documents`
--
ALTER TABLE `headset_documents`
  ADD CONSTRAINT `fk_headset_documents_inventory` FOREIGN KEY (`headset_id`) REFERENCES `headset_inventory` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `headset_inventory`
--
ALTER TABLE `headset_inventory`
  ADD CONSTRAINT `headset_inventory_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `laptop_documents`
--
ALTER TABLE `laptop_documents`
  ADD CONSTRAINT `fk_laptop_documents_inventory` FOREIGN KEY (`laptop_id`) REFERENCES `laptop_inventory` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_laptop_documents_uploader` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `laptop_history`
--
ALTER TABLE `laptop_history`
  ADD CONSTRAINT `laptop_history_ibfk_1` FOREIGN KEY (`laptop_id`) REFERENCES `laptop_inventory` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `laptop_history_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `laptop_inventory`
--
ALTER TABLE `laptop_inventory`
  ADD CONSTRAINT `laptop_inventory_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `pc_checks`
--
ALTER TABLE `pc_checks`
  ADD CONSTRAINT `pc_checks_ibfk_1` FOREIGN KEY (`pc_id`) REFERENCES `pc_inventory` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `pc_checks_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `pc_checks_ibfk_3` FOREIGN KEY (`checked_by`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `pc_documents`
--
ALTER TABLE `pc_documents`
  ADD CONSTRAINT `pc_documents_ibfk_1` FOREIGN KEY (`pc_id`) REFERENCES `pc_inventory` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `pc_documents_ibfk_2` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `pc_inventory`
--
ALTER TABLE `pc_inventory`
  ADD CONSTRAINT `pc_inventory_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `users_ibfk_1` FOREIGN KEY (`team_leader_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
