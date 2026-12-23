<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolResult;
use App\Models\Conversation;
use App\Search\HelpSearch;
use App\Search\Passage;

class SearchHelp implements Tool
{
    public function __construct(private HelpSearch $search) {}

    public function name(): string
    {
        return 'search_help';
    }

    public function description(): string
    {
        return 'Search the help centre: shipping, returns, warranty, payment, product care and how-to. '
            .'Use it before answering any question about how the shop or a product works. '
            .'Returns passages to cite, or a note that nothing was found.';
    }

    public function properties(): array
    {
        return ['query' => ['type' => 'string', 'description' => 'The question in one plain English sentence.']];
    }

    public function rules(): array
    {
        return ['query' => ['required', 'string', 'max:500']];
    }

    public function run(Conversation $conversation, array $input): ToolResult
    {
        $passages = $this->search->search($input['query']);
        if ($passages === []) {
            return ToolResult::data(['result' => 'Nothing in the help centre answers this.']);
        }

        return ToolResult::blocks(array_map(fn (Passage $p) => [
            'type' => 'search_result',
            'source' => "/help/{$p->slug}",
            'title' => $p->title,
            'content' => [['type' => 'text', 'text' => "{$p->heading}\n{$p->content}"]],
            'citations' => ['enabled' => true],
        ], $passages));
    }
}
