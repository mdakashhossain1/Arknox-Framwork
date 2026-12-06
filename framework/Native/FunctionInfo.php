<?php

declare(strict_types=1);

namespace Arknox\Native;

use PhpParser\Node;
use PhpParser\Node\Stmt\Function_;

final class FunctionInfo
{
    /** @var array<string, array{slot: int, type: string, reads: int, node: Node}> */
    public array $locals = [];

    /**
     * @param array<int, array{name: string, type: string}> $params
     */
    public function __construct(
        public readonly string $name,
        public readonly array $params,
        public readonly string $returnType,
        public readonly ?Function_ $node,
    ) {
    }

    public function label(): string
    {
        return 'fn_' . $this->name;
    }
}
