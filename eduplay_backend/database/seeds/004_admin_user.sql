-- Seed 004: Initial Super Admin User (onlinesu01@gmail.com)
-- To change password via SQL later, generate a new bcrypt/argon2id hash or use Password Reset.
INSERT INTO users (email, password_hash, role_type, status, is_minor, email_verified_at, welcome_reward_granted, created_at, updated_at)
VALUES ('onlinesu01@gmail.com', '$argon2id$v=19$m=65536,t=4,p=1$d0dqSU5aSXVKN0J0eS5OcA$mLM2swhdiO5en59uXXXj4YFDVH+vxYhpctajWnmx53w', 'admin', 'active', 0, UTC_TIMESTAMP(), 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role_type = 'admin', status = 'active', updated_at = UTC_TIMESTAMP();

INSERT IGNORE INTO profiles (user_id, display_name, alias_code, avatar_id, theme_id, preferred_lang, updated_at)
SELECT id, 'Platform Admin', 'ADM-MAIN', 'scholar-owl', 'royal-indigo', 'en', UTC_TIMESTAMP() FROM users WHERE email = 'onlinesu01@gmail.com';

INSERT IGNORE INTO user_roles (user_id, role_id, assigned_by, assigned_at)
SELECT id, 1, id, UTC_TIMESTAMP() FROM users WHERE email = 'onlinesu01@gmail.com';
