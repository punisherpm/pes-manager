-- Добавляет значение 'moderator' в users.role.
-- До этой миграции admin/users.php тихо проваливал UPDATE при выборе
-- роли 'модератор', потому что ENUM не содержал такого значения.

ALTER TABLE users
    MODIFY role ENUM('user','moderator','admin') NOT NULL DEFAULT 'user';
