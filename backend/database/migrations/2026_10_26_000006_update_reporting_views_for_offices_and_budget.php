<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the office, revision and GAD budget columns to the proposal summary view (MySQL/MariaDB only).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->isMysql()) {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE VIEW vw_proposal_summary AS
            SELECT p.id, p.title, p.status, p.revision, p.total_score, p.rating,
                   ROUND(COALESCE(p.total_score, 0) / 20 * 100, 2) AS score_percent,
                   o.code AS office_code, o.name AS office_name,
                   p.budget, p.gad_attribution_percent,
                   ROUND(COALESCE(p.budget, 0) * COALESCE(p.gad_attribution_percent, 0) / 100, 2) AS gad_budget,
                   s.name AS sender_name, s.email AS sender_email,
                   sc.name AS scorer_name, sc.email AS scorer_email,
                   p.created_at AS first_submitted_at, p.submitted_at, p.assigned_at, p.returned_at,
                   TIMESTAMPDIFF(HOUR, p.submitted_at, p.returned_at) AS turnaround_hours
            FROM proposals p
            INNER JOIN users s ON s.id = p.sender_id
            LEFT JOIN users sc ON sc.id = p.assigned_scorer_id
            LEFT JOIN offices o ON o.id = p.office_id
            WHERE p.deleted_at IS NULL
        SQL);
    }

    public function down(): void
    {
        if (! $this->isMysql()) {
            return;
        }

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
    }

    private function isMysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
