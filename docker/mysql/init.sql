CREATE DATABASE IF NOT EXISTS `advertising_system` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS `advertising_system_testing` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

GRANT ALL PRIVILEGES ON `advertising_system`.* TO 'ad_user'@'%';
GRANT ALL PRIVILEGES ON `advertising_system_testing`.* TO 'ad_user'@'%';

FLUSH PRIVILEGES;
