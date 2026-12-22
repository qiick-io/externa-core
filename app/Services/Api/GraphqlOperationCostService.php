<?php

declare(strict_types=1);

namespace App\Services\Api;

use GraphQL\Error\Error;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\FragmentDefinitionNode;
use GraphQL\Language\AST\FragmentSpreadNode;
use GraphQL\Language\AST\InlineFragmentNode;
use GraphQL\Server\RequestError;
use GraphQL\Utils\AST;
use Illuminate\Http\Request;
use Laragraph\Utils\BadRequestGraphQLException;
use Laragraph\Utils\RequestParser;
use Nuwave\Lighthouse\GraphQL;

/** Counts the operations selected by the same HTTP parser used for Lighthouse execution. */
final readonly class GraphqlOperationCostService
{
    public const int MAX_MUTATION_FIELDS = 5;

    public function __construct(private RequestParser $parser, private GraphQL $graphql) {}

    /** @return array{fields: int, mutations: int, isWithinLimit: bool} */
    public function measure(Request $request): array
    {
        $fields = 0;
        $mutations = 0;
        $limit = config()->integer('api.max_batch_size');

        try {
            $operations = $this->parser->parseRequest($request);
        } catch (RequestError|BadRequestGraphQLException) {
            // Lighthouse formats the error for a malformed HTTP operation.
            return ['fields' => 0, 'mutations' => 0, 'isWithinLimit' => true];
        }

        foreach (is_array($operations) ? $operations : [$operations] as $parameters) {
            try {
                $document = is_string($parameters->query)
                    ? $this->graphql->parse($parameters->query, hash('sha256', $parameters->query))
                    : (is_string($parameters->queryId) ? $this->graphql->loadPersistedQuery($parameters->queryId) : null);
            } catch (Error) {
                // Syntax errors and cache misses cannot execute a resolver.
                continue;
            }

            $operation = $document === null ? null : AST::getOperationAST($document, $parameters->operation);
            if ($operation === null) {
                continue;
            }

            $fragments = [];
            foreach ($document->definitions as $definition) {
                if ($definition instanceof FragmentDefinitionNode) {
                    $fragments[$definition->name->value] = $definition->selectionSet;
                }
            }

            $rootNames = [];
            $selectionSets = [$operation->selectionSet];
            while (($selectionSet = array_pop($selectionSets)) !== null) {
                foreach ($selectionSet->selections as $selection) {
                    if ($selection instanceof FieldNode) {
                        $rootNames[$selection->alias?->value ?? $selection->name->value] = true;
                    } elseif ($selection instanceof InlineFragmentNode) {
                        $selectionSets[] = $selection->selectionSet;
                    } elseif ($selection instanceof FragmentSpreadNode && isset($fragments[$selection->name->value])) {
                        $selectionSets[] = $fragments[$selection->name->value];
                        unset($fragments[$selection->name->value]);
                    }
                }
            }

            $operationFields = count($rootNames);
            $fields += $operationFields;
            if ($operation->operation === 'mutation') {
                $mutations += $operationFields;
            }

            if ($fields > $limit || $mutations > self::MAX_MUTATION_FIELDS) {
                return ['fields' => $fields, 'mutations' => $mutations, 'isWithinLimit' => false];
            }
        }

        return ['fields' => $fields, 'mutations' => $mutations, 'isWithinLimit' => true];
    }
}
