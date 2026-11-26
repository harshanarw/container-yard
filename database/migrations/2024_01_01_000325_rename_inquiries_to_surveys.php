<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Inquiry" was the first name of the container survey: one module, which
 * the screens already call Survey. The old Inquiry screens are removed and
 * the model, tables and columns take the Survey name.
 *
 *   inquiries           → surveys            (inquiry_no → survey_no, inquiry_type → survey_type)
 *   inquiry_checklists  → survey_checklists  (inquiry_id → survey_id)
 *   inquiry_photos      → survey_photos      (inquiry_id → survey_id)
 *   damages.inquiry_id  → survey_id
 *   estimates.inquiry_id→ survey_id
 *
 * Class names stored as data (documents, file assets, audit log, approvals,
 * portal links) follow: App\Models\Inquiry → App\Models\Survey.
 *
 * Container Inquiry (the container history screen) is a different thing and
 * is not touched. Foreign keys and index names keep their old names; MySQL
 * carries the constraints across a table or column rename.
 */
return new class extends Migration
{
    private const TABLES = [
        'inquiries'          => 'surveys',
        'inquiry_checklists' => 'survey_checklists',
        'inquiry_photos'     => 'survey_photos',
    ];

    /** table (new name) => [old column => new column] */
    private const COLUMNS = [
        'surveys'           => ['inquiry_no' => 'survey_no', 'inquiry_type' => 'survey_type'],
        'survey_checklists' => ['inquiry_id' => 'survey_id'],
        'survey_photos'     => ['inquiry_id' => 'survey_id'],
        'damages'           => ['inquiry_id' => 'survey_id'],
        'estimates'         => ['inquiry_id' => 'survey_id'],
    ];

    private const CLASSES = [
        'App\\Models\\Inquiry'          => 'App\\Models\\Survey',
        'App\\Models\\InquiryChecklist' => 'App\\Models\\SurveyChecklist',
        'App\\Models\\InquiryPhoto'     => 'App\\Models\\SurveyPhoto',
    ];

    /** table => column holding a model class name */
    private const CLASS_COLUMNS = [
        'documents'         => 'documentable_type',
        'file_assets'       => 'owner_type',
        'audit_logs'        => 'subject_type',
        'approval_requests' => 'approvable_type',
        'portal_tokens'     => 'tokenable_type',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $old => $new) {
            Schema::rename($old, $new);
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                DB::statement("ALTER TABLE `{$table}` RENAME COLUMN `{$old}` TO `{$new}`");
            }
        }
        $this->renameClasses(self::CLASSES);
    }

    public function down(): void
    {
        $this->renameClasses(array_flip(self::CLASSES));
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                DB::statement("ALTER TABLE `{$table}` RENAME COLUMN `{$new}` TO `{$old}`");
            }
        }
        foreach (self::TABLES as $old => $new) {
            Schema::rename($new, $old);
        }
    }

    private function renameClasses(array $map): void
    {
        foreach (self::CLASS_COLUMNS as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            foreach ($map as $from => $to) {
                DB::table($table)->where($column, $from)->update([$column => $to]);
            }
        }
    }
};
