<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Services\KnowledgeArticleDocxImporter;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * @see https://laravel.com/docs/12.x/artisan#command-structure
 */
class ImportKnowledgeArticles extends Command
{
    protected $signature = 'knowledge:import
        {department_slug : The target department slug}
        {path : Path to the source DOCX file}
        {--dry-run : Validate and print the import plan without writing}
        {--update : Update existing articles with matching normalized titles}';

    protected $description = 'Import knowledge articles from a department DOCX file.';

    public function handle(KnowledgeArticleDocxImporter $importer): int
    {
        $slug = (string) $this->argument('department_slug');
        $department = Department::query()->where('slug', $slug)->first();

        if ($department === null) {
            $this->error("Department with slug [{$slug}] does not exist.");

            return self::FAILURE;
        }

        try {
            $report = $importer->import(
                $department,
                (string) $this->argument('path'),
                (bool) $this->option('dry-run'),
                (bool) $this->option('update'),
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['Number', 'Title', 'Action', 'Notes'],
            $report['rows'],
        );
        $totals = $report['totals'];
        $this->info(
            "Created: {$totals['create']}; Updated: {$totals['update']}; ".
            "Skipped: {$totals['skip']}; Errors: {$totals['error']}."
        );

        return $report['hasErrors'] ? self::FAILURE : self::SUCCESS;
    }
}
