<?php

namespace CoenJacobs\Mozart\Replace\Support;

use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Scalar\String_;

trait DefineNameTrait
{
    /**
     * Named arguments can put the value before the constant name.
     */
    private function literalDefineName(FuncCall $call): ?String_
    {
        if (count($call->args) < 2) {
            return null;
        }

        foreach ($call->getArgs() as $index => $arg) {
            if ($arg->name?->toString() === 'constant_name' || ($index === 0 && $arg->name === null)) {
                return $arg->value instanceof String_ ? $arg->value : null;
            }
        }

        return null;
    }
}
