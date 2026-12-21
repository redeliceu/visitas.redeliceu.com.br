-- Chaves de cruzamento lead ↔ aluno para a sugestão na conferência de
-- matrícula (D-067). Só hashes: nome, telefone e e-mail não saem em texto.
-- Rodar no servidor MySQL 8 (ou MariaDB 10.0.5+) das bases do Sponte, como
-- administrador, na base de cada unidade.
-- Trocar: BANCO_DA_UNIDADE, IP_DO_VISITAS e SEGREDO_DAS_CHAVES (o mesmo valor
-- de SPONTE_CHAVE_SEGREDO no .env do Controle de Visitas). Não salvar o
-- segredo neste arquivo. O usuário visitas_leitura não tem SHOW VIEW, então
-- não enxerga o segredo na definição.
--
-- A normalização precisa ser idêntica à de app/Support/Sponte/SponteKeys.php:
-- primeiro nome sem acento e só a-z; telefone = DDD + últimos 8 dígitos;
-- e-mail em minúsculas.

CREATE OR REPLACE VIEW `BANCO_DA_UNIDADE`.`vw_visitas_matricula_chaves` AS
SELECT
    k.contrato_id,
    IF(k.nome IS NULL OR k.nascimento IS NULL, NULL,
        SHA2(CONCAT('SEGREDO_DAS_CHAVES', ':', k.nome, '|', k.nascimento), 256)) AS chave_nome_nasc,
    IF(k.nome IS NULL, NULL, SHA2(CONCAT('SEGREDO_DAS_CHAVES', ':', k.nome), 256)) AS chave_nome,
    IF(LENGTH(k.tel1) IN (10, 11),
        SHA2(CONCAT('SEGREDO_DAS_CHAVES', ':', LEFT(k.tel1, 2), RIGHT(k.tel1, 8)), 256), NULL) AS chave_tel1,
    IF(LENGTH(k.tel2) IN (10, 11),
        SHA2(CONCAT('SEGREDO_DAS_CHAVES', ':', LEFT(k.tel2, 2), RIGHT(k.tel2, 8)), 256), NULL) AS chave_tel2,
    IF(k.email LIKE '%@%', SHA2(CONCAT('SEGREDO_DAS_CHAVES', ':', k.email), 256), NULL) AS chave_email
FROM (
    SELECT
        e.enrollments_id AS contrato_id,
        REGEXP_SUBSTR(
            REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
            REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
            REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                LOWER(TRIM(COALESCE(s.name, e.student_name))),
            'á','a'),'à','a'),'â','a'),'ã','a'),'ä','a'),
            'é','e'),'è','e'),'ê','e'),'ë','e'),
            'í','i'),'ì','i'),'î','i'),'ï','i'),
            'ó','o'),'ò','o'),'ô','o'),'õ','o'),'ö','o'),
            'ú','u'),'ù','u'),'û','u'),'ü','u'),
            'ç','c'),'ñ','n'),
            '[a-z]+') AS nome,
        DATE_FORMAT(s.date_of_birth, '%Y-%m-%d') AS nascimento,
        IF(LENGTH(REGEXP_REPLACE(s.phone, '[^0-9]', '')) IN (12, 13)
                AND REGEXP_REPLACE(s.phone, '[^0-9]', '') LIKE '55%',
            SUBSTRING(REGEXP_REPLACE(s.phone, '[^0-9]', ''), 3),
            REGEXP_REPLACE(s.phone, '[^0-9]', '')) AS tel1,
        IF(LENGTH(REGEXP_REPLACE(s.mobile_phone, '[^0-9]', '')) IN (12, 13)
                AND REGEXP_REPLACE(s.mobile_phone, '[^0-9]', '') LIKE '55%',
            SUBSTRING(REGEXP_REPLACE(s.mobile_phone, '[^0-9]', ''), 3),
            REGEXP_REPLACE(s.mobile_phone, '[^0-9]', '')) AS tel2,
        LOWER(TRIM(s.email)) AS email
    FROM `BANCO_DA_UNIDADE`.`enrollments` e
    LEFT JOIN `BANCO_DA_UNIDADE`.`students` s ON s.student_id = e.student_id
) k;

GRANT SELECT ON `BANCO_DA_UNIDADE`.`vw_visitas_matricula_chaves` TO 'visitas_leitura'@'IP_DO_VISITAS';
