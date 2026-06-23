<?php
require_once __DIR__ . '/config.php';

try {
    $db = getDB();

    // Check if is_admin column exists
    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'is_admin'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN is_admin TINYINT(1) DEFAULT 0");
        echo "Added is_admin column\n";
    } else {
        echo "is_admin column already exists\n";
    }

    // Check if is_active column exists
    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'is_active'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN is_active TINYINT(1) DEFAULT 1");
        echo "Added is_active column\n";
    } else {
        echo "is_active column already exists\n";
    }

    // Email verification columns
    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'email_verified'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN email_verified TINYINT(1) DEFAULT 0");
        echo "Added email_verified column\n";
    } else {
        echo "email_verified already exists\n";
    }

    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'verification_token'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN verification_token VARCHAR(128) DEFAULT NULL");
        echo "Added verification_token column\n";
    } else {
        echo "verification_token already exists\n";
    }

    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'reset_token'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN reset_token VARCHAR(128) DEFAULT NULL");
        echo "Added reset_token column\n";
    } else {
        echo "reset_token already exists\n";
    }

    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'reset_token_expires'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN reset_token_expires DATETIME DEFAULT NULL");
        echo "Added reset_token_expires column\n";
    } else {
        echo "reset_token_expires already exists\n";
    }

    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'low_balance_notified'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN low_balance_notified TINYINT(1) DEFAULT 0");
        echo "Added low_balance_notified column\n";
    } else {
        echo "low_balance_notified already exists\n";
    }

    $stmt = $db->query("SHOW COLUMNS FROM users LIKE 'first_cv_used'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN first_cv_used TINYINT(1) DEFAULT 0");
        echo "Added first_cv_used column\n";
    } else {
        echo "first_cv_used already exists\n";
    }

    // Ensure credits default is 0
    $db->exec("ALTER TABLE users ALTER credits SET DEFAULT 0");
    echo "credits default set to 0\n";

    // Sync first_cv_used flag: set to 1 for users who have 2+ CVs (they clearly used their free one)
    // But leave users with 0-1 CVs as first_cv_used=0 so they get their free generation
    $db->exec("UPDATE users u SET u.first_cv_used = 1 WHERE u.id IN (SELECT user_id FROM cv_documents GROUP BY user_id HAVING COUNT(*) >= 2) AND u.first_cv_used = 0");
    echo "first_cv_used synced for users with 2+ CVs\n";

    // Create suggestions table
    $db->exec("CREATE TABLE IF NOT EXISTS suggestions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        user_email VARCHAR(255) NOT NULL,
        user_name VARCHAR(255) DEFAULT '',
        message TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id)
    )");
    echo "Suggestions table ready\n";

    // Ensure cv_documents has created_at
    $stmt = $db->query("SHOW COLUMNS FROM cv_documents LIKE 'created_at'");
    if ($stmt->rowCount() === 0) {
        $db->exec("ALTER TABLE cv_documents ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP");
        echo "Added created_at to cv_documents\n";
    } else {
        echo "cv_documents.created_at exists\n";
    }

    // Create cv_jobs table for queued generation
    $db->exec("CREATE TABLE IF NOT EXISTS cv_jobs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        status ENUM('pending','processing','completed','failed') DEFAULT 'pending',
        input_data JSON,
        progress VARCHAR(255) DEFAULT '',
        cv_id INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        completed_at TIMESTAMP NULL,
        INDEX idx_status (status),
        INDEX idx_user_id (user_id)
    )");
    echo "cv_jobs table ready\n";

    // Create user_photos table for My Photos feature
    $db->exec("CREATE TABLE IF NOT EXISTS user_photos (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        filename VARCHAR(255) NOT NULL,
        original_filename VARCHAR(255) DEFAULT '',
        source ENUM('upload','ai_generated') DEFAULT 'upload',
        ai_model VARCHAR(50) DEFAULT NULL,
        prompt_used TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id)
    )");
    echo "user_photos table ready\n";

    // Create payments table if not exists
    $db->exec("CREATE TABLE IF NOT EXISTS payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        payment_method VARCHAR(50) NOT NULL,
        payment_id VARCHAR(255) NOT NULL,
        package VARCHAR(50) NOT NULL,
        credits INT NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        currency VARCHAR(10) DEFAULT 'USD',
        status VARCHAR(50) DEFAULT 'pending',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id),
        INDEX idx_payment_id (payment_id)
    )");
    echo "payments table ready\n";

    // Create certificates table if not exists
    $db->exec("CREATE TABLE IF NOT EXISTS certificates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        cert_name VARCHAR(255) NOT NULL,
        cert_number VARCHAR(100) DEFAULT '',
        accred_number VARCHAR(100) DEFAULT '',
        payment_id VARCHAR(255) NOT NULL,
        status VARCHAR(50) DEFAULT 'completed',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id),
        INDEX idx_payment_id (payment_id)
    )");
    echo "certificates table ready\n";

    // Create usage_history table if not exists
    $db->exec("CREATE TABLE IF NOT EXISTS usage_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        action_type VARCHAR(50) NOT NULL,
        description TEXT,
        credits_used DECIMAL(10,2) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id),
        INDEX idx_action_type (action_type)
    )");
    echo "usage_history table ready\n";

    // Ensure admin account exists
    $adminEmail = 'admin@cloudcv.ai';
    $stmt = $db->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$adminEmail]);
    if ($stmt->fetch()) {
        $db->prepare('UPDATE users SET is_admin = 1, email_verified = 1 WHERE email = ?')->execute([$adminEmail]);
        echo "Admin account verified\n";
    } else {
        echo "Admin account not found - create via signup first\n";
    }

    // Mark old users as email_verified (signed up before verification was required)
    // Only verify users created before 2026-05-29 (when verification was added)
    $db->exec("UPDATE users SET email_verified = 1 WHERE email_verified = 0 AND created_at < '2026-05-29 00:00:00'");
    echo "Existing users marked as verified\n";

    echo "\nMigration completed successfully!\n";

} catch (Exception $e) {
    echo "Migration error: " . $e->getMessage() . "\n";
}
