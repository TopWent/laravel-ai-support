<?php

namespace App\Console\Commands;

use App\Search\HelpSearch;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('eval:retrieval {--min-recall=0 : Fail if the right article is among the passages less often, 0 to 1}')]
#[Description('Measure how well the help search finds the right article')]
class EvalRetrieval extends Command
{
    public function handle(HelpSearch $search): int
    {
        if (DB::table('article_ingestions')->whereColumn('indexed_version', '<', 'version')->exists()) {
            $this->error('Some articles are not indexed yet. Is the ingest service running?');

            return self::FAILURE;
        }

        $questions = require base_path('evals/retrieval.php');

        $ranks = [];
        foreach ($questions['answerable'] as [$question, $slugs]) {
            $passages = $search->search($question);
            $right = array_intersect(array_column($passages, 'slug'), $slugs);
            $ranks[] = $right === [] ? null : array_key_first($right) + 1;
            if ($right === []) {
                $this->line("missed: {$question} (found ".($passages[0]->slug ?? 'nothing').')');
            }
        }

        $turnedAway = 0;
        foreach ($questions['unanswerable'] as $question) {
            $turnedAway += $search->search($question) === [] ? 1 : 0;
        }

        $total = count($ranks);
        $found = count(array_filter($ranks));
        $this->table(['', ''], [
            ['Right article in the first passage', $this->share(count(array_keys($ranks, 1, true)), $total)],
            ['Right article in the '.HelpSearch::PASSAGES.' passages', $this->share($found, $total)],
            ['Unanswerable questions that find nothing', $this->share($turnedAway, count($questions['unanswerable']))],
        ]);

        return $found / $total >= (float) $this->option('min-recall') ? self::SUCCESS : self::FAILURE;
    }

    private function share(int $part, int $total): string
    {
        return "{$part} of {$total} (".round(100 * $part / $total).'%)';
    }
}
