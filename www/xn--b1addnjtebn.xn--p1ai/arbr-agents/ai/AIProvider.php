<?php
declare(strict_types=1);

namespace ARBR\AI;

interface AIProvider
{
    /**
     * @return array{
     *   text:string,
     *   model:string,
     *   usage:array<string,int>
     * }
     */
    public function complete(string $systemPrompt, string $userPrompt): array;
}
