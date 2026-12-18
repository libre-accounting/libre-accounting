<?php

namespace App\Utilities\ApiDocs;

use App\Http\Middleware\DateFormat;
use Dedoc\Scramble\Contracts\RuleTransformer;
use Dedoc\Scramble\Support\Generator\Types\NumberType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Dedoc\Scramble\Support\Generator\Types\UnknownType;
use Dedoc\Scramble\Support\OperationExtensions\RulesExtractor\RulesMapper;
use Dedoc\Scramble\Support\RuleTransforming\NormalizedRule;
use Dedoc\Scramble\Support\RuleTransforming\RuleTransformerContext;

/**
 * Tells the API documentation how to send what the app's own rules check: amounts as
 * numbers, which the money middleware never misreads, and dates in the format validated.
 */
class ValidationRules implements RuleTransformer
{
    public function __construct(private RulesMapper $mapper) {}

    public function shouldHandle(NormalizedRule $rule): bool
    {
        return in_array($rule->getRule(), ['amount', 'gt', 'gte', 'date_format'], true);
    }

    public function toSchema(Type $previous, NormalizedRule $rule, RuleTransformerContext $context): Type
    {
        $name = $rule->getRule();
        $parameters = $rule->getParameters();

        if ($name === 'amount') {
            // amount:0 lets zero through as well; plain amount wants more than zero
            return $this->number($previous, in_array('0', $parameters, true) ? 0 : null);
        }

        // gt and gte on a field without a type rule compare numbers, as for currency rates
        if (in_array($name, ['gt', 'gte'], true) && $previous instanceof UnknownType && is_numeric($parameters[0] ?? null)) {
            return $this->number($previous, $name === 'gte' ? (float) $parameters[0] : null);
        }

        if ($name === 'date_format' && ($parameters[0] ?? null) === 'Y-m-d H:i:s') {
            return $this->dateTime($previous, $context->field);
        }

        // What Scramble does without this extension: date formats, and gt/gte of typed fields untouched
        return method_exists($this->mapper, $name) ? $this->mapper->$name($previous, $parameters, $context) : $previous;
    }

    protected function number(Type $previous, ?float $min): Type
    {
        return (new NumberType)->addProperties($previous)->setMin($min);
    }

    /**
     * Not the ISO date-time the rule would map to: the format has a space and no offset.
     */
    protected function dateTime(Type $previous, string $field): Type
    {
        $description = '`Y-m-d H:i:s`, such as `2026-03-01 14:30:00`.';

        if (in_array($field, DateFormat::FIELDS, true)) {
            $description .= ' An ISO 8601 date-time also works, its offset dropped; a date alone, or midnight, gets the current time of day.';
        }

        return (new StringType)->addProperties($previous)->setDescription($description)->example('2026-03-01 14:30:00');
    }
}
