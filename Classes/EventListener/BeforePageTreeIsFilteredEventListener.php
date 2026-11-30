<?php
declare(strict_types=1);

namespace Lemming\PageTreeFilter\EventListener;

use Lemming\PageTreeFilter\Filter\FilterState;
use Lemming\PageTreeFilter\Utility\ConfigurationUtility;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Backend\Tree\Repository\BeforePageTreeIsFilteredEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class BeforePageTreeIsFilteredEventListener
{
    private const ALLOWED_TABLE_FIELDS = [
        'tt_content:CType',
    ];
    // allowed fields, regardless of table
    private const ALLOWED_FIELDS = [
        'uid',
    ];

    public function __construct(
        private readonly FilterState $filterState,
        private readonly ConnectionPool $connectionPool,
        private readonly TcaSchemaFactory $tcaSchemaFactory,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    #[AsEventListener(
        identifier: 'pagetreefilter/filter',
        after: 'page-tree-uid-provider, page-tree-wildcard-alias-filter, page-tree-translated-pages-filter, page-tree-frontend-uri-provider'
    )]
    public function __invoke(BeforePageTreeIsFilteredEvent $event): void
    {
        if (!ConfigurationUtility::isWizardEnabled()) {
            return;
        }

        [$table, $constraints, $remainingSearchPhrase] = $this->extractConstraints($event->searchPhrase);
        if ($table === '') {
            return;
        }

        $this->filterState->pageUids = [];
        $this->filterState->erroneous = !$this->isValid($table, $constraints);
        if ($this->filterState->erroneous) {
            return;
        }

        $pageUids = $this->getFilteredPageUids($table, $constraints);
        if ($pageUids === []) {
            return;
        }
        $this->filterState->pageUids = $pageUids;

        // The search parts of the core listeners searched for the whole phrase including the filter
        $expressionBuilder = $event->queryBuilder->expr();
        $searchParts = $expressionBuilder->and($expressionBuilder->in('uid', $pageUids));
        if ($remainingSearchPhrase !== '') {
            $remainingSearchEvent = $this->eventDispatcher->dispatch(
                new BeforePageTreeIsFilteredEvent($expressionBuilder->or(), [], $remainingSearchPhrase, $event->queryBuilder)
            );
            $remainingSearchParts = $remainingSearchEvent->searchParts;
            if ($remainingSearchEvent->searchUids !== []) {
                $remainingSearchParts = $remainingSearchParts->with(
                    $expressionBuilder->in('uid', array_map('intval', $remainingSearchEvent->searchUids))
                );
            }
            if ($remainingSearchParts->count() > 0) {
                $searchParts = $searchParts->with($remainingSearchParts);
            }
        }
        $event->searchParts = $searchParts;
        $event->searchUids = [];
    }

    /**
     * @return array{0: string, 1: array<int, array{field: string, value: string}>, 2: string}
     */
    private function extractConstraints(string $searchPhrase): array
    {
        $table = '';
        $constraints = [];
        $remainingSearchPhraseParts = [];
        foreach (GeneralUtility::trimExplode(' ', $searchPhrase, true) as $queryPart) {
            $filter = GeneralUtility::trimExplode('=', $queryPart);
            if (count($filter) !== 2) {
                $remainingSearchPhraseParts[] = $queryPart;
            } elseif ($filter[0] === 'table') {
                $table = $filter[1];
            } else {
                $constraints[] = [
                    'field' => $filter[0],
                    'value' => $filter[1],
                ];
            }
        }

        return [$table, $constraints, implode(' ', $remainingSearchPhraseParts)];
    }

    private function isValid(string $table, array $constraints): bool
    {
        $backendUser = $this->getBackendUser();
        if (!$this->tcaSchemaFactory->has($table)) {
            return false;
        }
        if (!$backendUser->isAdmin() && !$backendUser->check('tables_select', $table)) {
            return false;
        }

        $schema = $this->tcaSchemaFactory->get($table);
        foreach ($constraints as $constraint) {
            if (!$schema->hasField($constraint['field'])) {
                // only if admin or field in ALLOWED_FIELDS: field can also be used if not in TCA, but exists in table
                if (
                    ($backendUser->isAdmin() || in_array($constraint['field'], self::ALLOWED_FIELDS, true))
                    && $this->hasColumn($table, $constraint['field'])
                ) {
                    continue;
                }
                return false;
            }
            $tableField = $table . ':' . $constraint['field'];
            if (
                !$backendUser->isAdmin() &&
                !in_array($tableField, self::ALLOWED_TABLE_FIELDS, true) &&
                !$backendUser->check('non_exclude_fields', $tableField)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return int[]
     */
    private function getFilteredPageUids(string $table, array $constraints): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder
            ->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class))
            ->add(GeneralUtility::makeInstance(WorkspaceRestriction::class));

        $field = $table === 'pages' ? 'uid' : 'pid';
        $query = $queryBuilder
            ->select($field)
            ->from($table)
            ->groupBy($field);
        if ($table === 'pages') {
            $query->addSelect('l10n_parent')->addGroupBy('l10n_parent');
        }

        foreach ($constraints as $constraint) {
            if (str_contains($constraint['value'], '*')) {
                $like = str_replace('*', '', $constraint['value']);
                $parts = explode('*', $constraint['value']);
                $leftLike = empty($parts[0]) ? '%' : '';
                $rightLike = empty(array_pop($parts)) ? '%' : '';
                $query->andWhere(
                    $queryBuilder->expr()->like(
                        $constraint['field'],
                        $queryBuilder->createNamedParameter($leftLike . $queryBuilder->escapeLikeWildcards($like) . $rightLike)
                    )
                );
            } elseif (empty($constraint['value']) && $this->isNullableColumn($table, $constraint['field'])) {
                $query->andWhere(
                    $queryBuilder->expr()->or(
                        $queryBuilder->expr()->isNull($constraint['field']),
                        $queryBuilder->expr()->eq($constraint['field'], $queryBuilder->createNamedParameter(''))
                    )
                );
            } else {
                $query->andWhere(
                    $queryBuilder->expr()->eq($constraint['field'], $queryBuilder->createNamedParameter($constraint['value']))
                );
            }
        }

        $pageUids = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $pageUids[] = (int)$row[$field];
            if ($table === 'pages' && $row['l10n_parent'] > 0) {
                $pageUids[] = (int)$row['l10n_parent'];
            }
        }

        return array_values(array_unique($pageUids));
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->connectionPool->getConnectionForTable($table)
            ->createSchemaManager()
            ->introspectTable($table)
            ->hasColumn($column);
    }

    private function isNullableColumn(string $table, string $column): bool
    {
        return !$this->connectionPool->getConnectionForTable($table)
            ->createSchemaManager()
            ->introspectTable($table)
            ->getColumn($column)
            ->getNotnull();
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
