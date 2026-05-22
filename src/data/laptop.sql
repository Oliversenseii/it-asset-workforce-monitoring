-- Create laptop inventory table
CREATE TABLE IF NOT EXISTS laptop_inventory (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NULL,
    laptop_name VARCHAR(100) NOT NULL,
    laptop_serial VARCHAR(100) NOT NULL UNIQUE,
    charger_brand VARCHAR(50) NOT NULL,
    charger_model VARCHAR(100),
    charger_serial VARCHAR(100) NOT NULL UNIQUE,
    date_issued DATE NOT NULL,
    notes TEXT NULL,
    office ENUM('Camerino', 'Guevarra') NOT NULL DEFAULT 'Camerino',
    status ENUM('Active', 'Returned', 'Maintenance', 'Lost') NOT NULL DEFAULT 'Active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

ALTER TABLE laptop_inventory 
ADD COLUMN laptop_password VARCHAR(255) NULL DEFAULT NULL AFTER laptop_number;
-- Create laptop assignment history table
CREATE TABLE IF NOT EXISTS laptop_history (
    id INT PRIMARY KEY AUTO_INCREMENT,
    laptop_id INT NOT NULL,
    user_id INT NULL,
    action ENUM('Issued', 'Returned', 'Maintenance', 'Transferred') NOT NULL,
    date DATE NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (laptop_id) REFERENCES laptop_inventory(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

-- indexes
CREATE INDEX idx_laptop_office ON laptop_inventory(office);
CREATE INDEX idx_laptop_status ON laptop_inventory(status);
CREATE INDEX idx_laptop_serial ON laptop_inventory(laptop_serial);
CREATE INDEX idx_charger_serial ON laptop_inventory(charger_serial);
CREATE INDEX idx_laptop_history_date ON laptop_history(date);

CREATE TABLE IF NOT EXISTS `laptop_brands` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `brand_name` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `brand_name` (`brand_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Create headset_brands table
CREATE TABLE IF NOT EXISTS `headset_brands` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `brand_name` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `brand_name` (`brand_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Equipment History Table for tracking changes
CREATE TABLE IF NOT EXISTS equipment_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    equipment_id INT NOT NULL,
    equipment_name VARCHAR(255) NOT NULL,
    quantity_before INT NOT NULL,
    quantity_after INT NOT NULL,
    action VARCHAR(50) NOT NULL,
    changed_by INT NULL,
    changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    notes TEXT NULL,
    FOREIGN KEY (equipment_id) REFERENCES equipment_inventory(id) ON DELETE CASCADE,
    FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_equipment_id (equipment_id),
    INDEX idx_changed_at (changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Equipment Inventory Table
CREATE TABLE IF NOT EXISTS equipment_inventory (
    id INT AUTO_INCREMENT PRIMARY KEY,
    equipment_name VARCHAR(255) NOT NULL,
    quantity INT NOT NULL DEFAULT 0,
    date_of_inventory DATE NOT NULL,
    date_of_check DATE NULL,
    type_of_equipment VARCHAR(100) NULL,
    office ENUM('Camerino', 'Guevarra') NULL,
    notes TEXT NULL,
    status ENUM('Available', 'In Use', 'Defective', 'Pedestal') DEFAULT 'Available',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_by INT NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_equipment_name (equipment_name),
    INDEX idx_date_inventory (date_of_inventory),
    INDEX idx_office (office),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add office column
ALTER TABLE equipment_inventory 
ADD COLUMN office ENUM('Camerino', 'Guevarra') NULL AFTER type_of_equipment;

-- Add index for office column for better query performance
ALTER TABLE equipment_inventory 
ADD INDEX idx_office (office);

-- Add new columns for status-specific quantities
ALTER TABLE equipment_inventory 
ADD COLUMN quantity_available INT NOT NULL DEFAULT 0 AFTER quantity,
ADD COLUMN quantity_in_use INT NOT NULL DEFAULT 0 AFTER quantity_available,
ADD COLUMN quantity_defective INT NOT NULL DEFAULT 0 AFTER quantity_in_use,
ADD COLUMN quantity_in_pedestal INT NOT NULL DEFAULT 0 AFTER quantity_defective,
ADD COLUMN quantity_not_used    INT NOT NULL DEFAULT 0 AFTER quantity_in_pedestal;

-- Add indexes for better query performance
ALTER TABLE equipment_inventory 
ADD INDEX idx_quantity_available (quantity_available),
ADD INDEX idx_quantity_in_use (quantity_in_use),
ADD INDEX idx_quantity_defective (quantity_defective),
ADD INDEX idx_quantity_in_pedestal (quantity_in_pedestal),
ADD INDEX idx_quantity_not_used    (quantity_not_used);

-- PC Inventory Table
CREATE TABLE IF NOT EXISTS pc_inventory (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    pc_number VARCHAR(50) NOT NULL UNIQUE,
    pc_cpu VARCHAR(255) NOT NULL,
    pc_ram VARCHAR(100) NOT NULL,
    pc_mobo VARCHAR(255) NOT NULL,
    condition_status ENUM('Used', 'Available', 'Defective') DEFAULT 'Available',
    ip_address VARCHAR(45) NULL,
    date_received DATE NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- PC Brands Table (for CPU brands if needed)
CREATE TABLE IF NOT EXISTS pc_cpu_brands (
    id INT AUTO_INCREMENT PRIMARY KEY,
    brand_name VARCHAR(100) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- PC Motherboard Brands Table
CREATE TABLE IF NOT EXISTS pc_mobo_brands (
    id INT AUTO_INCREMENT PRIMARY KEY,
    brand_name VARCHAR(100) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- PC Daily Checks Table
CREATE TABLE IF NOT EXISTS pc_checks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pc_id INT NOT NULL,
    user_id INT NULL,
    check_date DATE NOT NULL,
    condition_status ENUM('Used', 'Available', 'Defective') NOT NULL,
    ip_address VARCHAR(45) NULL,
    remarks TEXT NULL,
    checked_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (pc_id) REFERENCES pc_inventory(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (checked_by) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY unique_pc_check (pc_id, check_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users ADD COLUMN dashboard_style VARCHAR(10) DEFAULT 'box';

-- Add team_leader_id column to users table
ALTER TABLE users ADD COLUMN team_leader_id INT NULL AFTER office;
ALTER TABLE users ADD FOREIGN KEY (team_leader_id) REFERENCES users(id) ON DELETE SET NULL;

-- ========================================
-- ANNOUNCEMENTS SYSTEM DATABASE SCHEMA
-- ========================================

-- Table: announcements
-- Stores all announcements created by admins
CREATE TABLE `announcements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `content` text NOT NULL,
  `priority` enum('Low','Normal','High','Urgent') NOT NULL DEFAULT 'Normal',
  `category` enum('General','Maintenance','Update','Policy','Emergency','Other') NOT NULL DEFAULT 'General',
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `send_email` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `created_by` (`created_by`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_is_active` (`is_active`),
  KEY `idx_priority` (`priority`),
  CONSTRAINT `announcements_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: announcement_recipients
-- Stores which users should receive which announcements
CREATE TABLE `announcement_recipients` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `announcement_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_announcement_user` (`announcement_id`,`user_id`),
  KEY `user_id` (`user_id`),
  KEY `idx_is_read` (`is_read`),
  KEY `idx_announcement_user` (`announcement_id`,`user_id`),
  CONSTRAINT `announcement_recipients_ibfk_1` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE,
  CONSTRAINT `announcement_recipients_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: announcement_attachments
-- Stores file attachments for announcements (optional)
CREATE TABLE `announcement_attachments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `announcement_id` int(11) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` int(11) NOT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `announcement_id` (`announcement_id`),
  CONSTRAINT `announcement_attachments_ibfk_1` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Indexes for performance
CREATE INDEX idx_recipients_unread ON announcement_recipients(user_id, is_read);
CREATE INDEX idx_announcements_active ON announcements(is_active, created_at DESC);

CREATE TABLE `headset_documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `headset_id` int(11) NOT NULL COMMENT 'FK to headset_inventory.id',
  `file_name` varchar(255) NOT NULL COMMENT 'Original uploaded filename',
  `stored_name` varchar(255) NOT NULL COMMENT 'Unique filename on server',
  `file_path` varchar(500) NOT NULL COMMENT 'Relative path from project root',
  `file_size` int(11) NOT NULL DEFAULT 0 COMMENT 'Size in bytes',
  `uploaded_by` int(11) DEFAULT NULL COMMENT 'User ID who uploaded',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_headset_id` (`headset_id`),
  KEY `idx_headset_created` (`headset_id`, `created_at`),
  CONSTRAINT `fk_headset_documents_inventory`
    FOREIGN KEY (`headset_id`) REFERENCES `headset_inventory` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='PDF documents attached to headset_inventory records (max 5 per headset)';


CREATE TABLE `laptop_documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `laptop_id` int(11) NOT NULL COMMENT 'FK to laptop_inventory.id',
  `file_name` varchar(255) NOT NULL COMMENT 'Original uploaded filename',
  `stored_name` varchar(255) NOT NULL COMMENT 'Unique filename on server',
  `file_path` varchar(500) NOT NULL COMMENT 'Relative path from project root',
  `file_size` int(11) NOT NULL DEFAULT 0 COMMENT 'Size in bytes',
  `uploaded_by` int(11) DEFAULT NULL COMMENT 'User ID who uploaded',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_laptop_id` (`laptop_id`),
  KEY `idx_laptop_created` (`laptop_id`, `created_at`),
  CONSTRAINT `fk_laptop_documents_inventory`
    FOREIGN KEY (`laptop_id`) REFERENCES `laptop_inventory` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_laptop_documents_uploader`
    FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='PDF documents attached to laptop_inventory records (max 5 per laptop)';

  CREATE TABLE `pc_documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `pc_id` int(11) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `stored_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` int(11) NOT NULL,
  `uploaded_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `pc_id` (`pc_id`),
  CONSTRAINT `pc_documents_ibfk_1` FOREIGN KEY (`pc_id`) REFERENCES `pc_inventory` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pc_documents_ibfk_2` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `admin_webmail` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `full_name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(500) NOT NULL,
  `notes` text DEFAULT NULL,
  `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;