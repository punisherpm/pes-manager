-- Картинка трофея, выбираемая админом для соревнования и шаблона (файл в uploads/trophy/).
-- При завершении соревнования копируется в trophies.trophy_image (снапшот).
ALTER TABLE competitions          ADD COLUMN trophy_image VARCHAR(160) DEFAULT NULL;
ALTER TABLE competition_templates ADD COLUMN trophy_image VARCHAR(160) DEFAULT NULL;
ALTER TABLE trophies              ADD COLUMN trophy_image VARCHAR(160) DEFAULT NULL;
