<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reporting views, an audit trigger and a stored procedure (MySQL/MariaDB only).
 * Carried over from the original WGAD schema; skipped on other drivers (e.g. the SQLite test database).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->isMysql()) {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE VIEW vw_audit_enriched AS
            SELECT a.id, a.created_at, a.action, a.details, a.ip_address,
                   u.id AS user_id, u.name AS user_name, u.email AS user_email, u.role AS user_role,
                   p.id AS proposal_id, p.title AS proposal_title, p.status AS proposal_status
            FROM audit_logs a
            LEFT JOIN users u ON u.id = a.user_id
            LEFT JOIN proposals p ON p.id = a.proposal_id
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE VIEW vw_proposal_summary AS
            SELECT p.id, p.title, p.status, p.total_score, p.rating,
                   ROUND(COALESCE(p.total_score, 0) / 20 * 100, 2) AS score_percent,
                   s.name AS sender_name, s.email AS sender_email,
                   sc.name AS scorer_name, sc.email AS scorer_email,
                   p.created_at AS submitted_at, p.assigned_at, p.returned_at,
                   TIMESTAMPDIFF(HOUR, p.created_at, p.returned_at) AS turnaround_hours
            FROM proposals p
            INNER JOIN users s ON s.id = p.sender_id
            LEFT JOIN users sc ON sc.id = p.assigned_scorer_id
            WHERE p.deleted_at IS NULL
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE VIEW vw_scorer_workload AS
            SELECT u.id AS scorer_id, u.name AS scorer_name,
                   COUNT(p.id) AS assigned_total,
                   SUM(CASE WHEN p.status = 'now_grading' THEN 1 ELSE 0 END) AS in_progress,
                   SUM(CASE WHEN p.status = 'finished' THEN 1 ELSE 0 END) AS finished,
                   ROUND(AVG(p.total_score), 2) AS average_score
            FROM users u
            LEFT JOIN proposals p ON p.assigned_scorer_id = u.id AND p.deleted_at IS NULL
            WHERE u.role = 'scorer'
            GROUP BY u.id, u.name
        SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS trg_proposals_status_audit');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_proposals_status_audit
            AFTER UPDATE ON proposals
            FOR EACH ROW
            BEGIN
                IF NEW.status <> OLD.status THEN
                    INSERT INTO audit_logs (user_id, action, proposal_id, details, created_at)
                    VALUES (NULL, 'db_status_changed', NEW.id,
                            CONCAT('Status changed from ', OLD.status, ' to ', NEW.status), NOW());
                END IF;
            END
        SQL);

        DB::unprepared('DROP PROCEDURE IF EXISTS sp_proposal_score_breakdown');
        DB::unprepared(<<<'SQL'
            CREATE PROCEDURE sp_proposal_score_breakdown(IN p_proposal_id BIGINT UNSIGNED)
            BEGIN
                SELECT q.item_code, q.question_text, q.max_score, ps.score, ps.comment
                FROM questions q
                LEFT JOIN proposal_scores ps ON ps.question_id = q.id AND ps.proposal_id = p_proposal_id
                WHERE q.is_active = 1
                ORDER BY q.sort_order;
            END
        SQL);
    }

    public function down(): void
    {
        if (! $this->isMysql()) {
            return;
        }

        DB::unprepared('DROP PROCEDURE IF EXISTS sp_proposal_score_breakdown');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_proposals_status_audit');
        DB::unprepared('DROP VIEW IF EXISTS vw_scorer_workload');
        DB::unprepared('DROP VIEW IF EXISTS vw_proposal_summary');
        DB::unprepared('DROP VIEW IF EXISTS vw_audit_enriched');
    }

    private function isMysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
