<?php

namespace App\Assistant\Tools;

use App\Models\Conversation;
use App\Models\Message;
use App\Search\HelpSearch;
use App\Search\Passage;
use Illuminate\Contracts\JsonSchema\JsonSchema;

class SearchHelp extends SupportTool
{
    public function __construct(Message $reply, private HelpSearch $search)
    {
        parent::__construct($reply);
    }

    public function name(): string
    {
        return 'search_help';
    }

    public function description(): string
    {
        return 'Search the help center: shipping, returns, warranty, payment, product care and how-to. '
            .'Use it before answering any question about how the shop or a product works. '
            .'Returns passages of articles, or a note that nothing was found.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['query' => $schema->string()->description('The question in one plain English sentence.')->required()];
    }

    protected function rules(): array
    {
        return ['query' => ['required', 'string', 'max:500']];
    }

    protected function run(Conversation $conversation, array $input): array
    {
        $passages = $this->search->search($input['query']);
        if ($passages === []) {
            return ['result' => 'Nothing in the help center answers this.'];
        }

        return ['passages' => array_map(fn (Passage $passage) => [
            'article' => $passage->slug,
            'title' => $passage->title,
            'text' => "{$passage->heading}\n{$passage->content}",
        ], $passages)];
    }
}
