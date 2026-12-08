-- Acesso do Controle de Visitas às bases das aplicações do Sponte (D-053).
-- Rodar no servidor MySQL dessas bases, como administrador.
-- Trocar: BANCO_DA_UNIDADE, IP_DO_VISITAS ('localhost' se for o mesmo
-- servidor) e SENHA_FORTE. Não salvar a senha neste arquivo.

-- 1) Uma vez só:
CREATE USER 'visitas_leitura'@'IP_DO_VISITAS' IDENTIFIED BY 'SENHA_FORTE';

-- 2) Repetir para a base de cada unidade. A view não expõe dados pessoais.
CREATE OR REPLACE VIEW `BANCO_DA_UNIDADE`.`vw_visitas_matriculas` AS
SELECT
    `enrollments_id`   AS `contrato_id`,
    `student_id`       AS `aluno_id`,
    `enrollment_date`  AS `data_matricula`,
    `start_date`       AS `data_inicio`,
    `type_of_contract` AS `tipo`,
    `status`           AS `situacao`
FROM `BANCO_DA_UNIDADE`.`enrollments`;

GRANT SELECT ON `BANCO_DA_UNIDADE`.`vw_visitas_matriculas` TO 'visitas_leitura'@'IP_DO_VISITAS';
