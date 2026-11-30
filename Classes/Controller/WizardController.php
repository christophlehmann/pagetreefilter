<?php
declare(strict_types=1);

namespace Lemming\PageTreeFilter\Controller;

use Lemming\PageTreeFilter\Utility\ConfigurationUtility;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Controller\ContentElement\NewContentElementController;
use TYPO3\CMS\Backend\Controller\Event\ModifyNewContentElementWizardItemsEvent;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconProvider\BitmapIconProvider;
use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;
use TYPO3\CMS\Core\Imaging\IconRegistry;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class WizardController extends NewContentElementController
{
    protected IconRegistry $iconRegistry;

    protected IconFactory $iconFactory;

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        if (ConfigurationUtility::isWizardEnabled()) {
            $queryParameters = $request->getQueryParams();
            $queryParameters['id'] = ConfigurationUtility::getPageId();
            $requestWithPageId = $request->withQueryParams($queryParameters);

            return parent::handleRequest($requestWithPageId);
        }

        return new HtmlResponse('Error', 500);
    }

    public function wizardAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->id || $this->pageInfo === []) {
            return new HtmlResponse($this->getLanguageService()->sL('LLL:EXT:pagetreefilter/Resources/Private/Language/locallang.xlf:wizard_error_message'));
        }

        // Get processed and modified wizard items
        $wizardItems = $this->eventDispatcher->dispatch(
            new ModifyNewContentElementWizardItemsEvent(
                parent::getWizards($request),
                $this->pageInfo,
                $this->colPos,
                $this->sys_language,
                $this->uid_pid,
                $request,
            )
        )->getWizardItems();

        $tabs = $this->groupContentElements($wizardItems);
        $tabs = $this->appendContentTypesHavingNoWizardItem($tabs);
        $usedContentTypes = $this->getUsedContentTypes();
        $knownContentTypes = [];
        foreach ($tabs as $tabKey => $tab) {
            foreach ($tab['items'] as $itemKey => $item) {
                if (isset($item['contentType'])) {
                    $knownContentTypes[] = $item['contentType'];
                    $tabs[$tabKey]['items'][$itemKey]['disabled'] = !in_array($item['contentType'], $usedContentTypes, true);
                }
            }
        }
        $tabs['records'] = $this->getRecordsTab();
        $tabs['pagetypes'] = $this->getPageTypesTab();
        $unknownContentTypes = array_diff($usedContentTypes, $knownContentTypes);
        if ($unknownContentTypes !== [] && $this->getBackendUser()->isAdmin()) {
            $tabs['unknown'] = $this->getUnknownContentTypesTab($unknownContentTypes);
        }

        $menuItems = [];
        foreach ($tabs as $tab) {
            if ($tab['items'] === []) {
                continue;
            }
            $contentItems = [];
            foreach ($tab['items'] as $itemKey => $item) {
                $contentItems[] = [
                    'wizardInformation' => $item,
                    'wizardKey' => $itemKey,
                    'icon' => $this->iconFactory->getIcon(($item['iconIdentifier'] ?? ''), IconSize::MEDIUM, ($item['iconOverlay'] ?? ''))->render(),
                ];
            }
            $menuItems[] = [
                'label' => $tab['label'],
                'contentItems' => $contentItems,
            ];
        }

        $view = $this->backendViewFactory->create($request);
        $view->assignMultiple([
            'tabsMenuItems' => $menuItems,
            'tabsMenuId' => 'DTM-a31afc8fb616dc290e6626a9f3c9c433', // Just a unique id starting with DTM-
        ]);

        return new HtmlResponse($view->render('Wizard'));
    }

    /**
     * The filter wizard is not bound to a column, so column restrictions
     * of the backend layout must not remove content elements.
     */
    protected function removeWizardsByBackendLayoutColPosRestriction(array $wizardGroups, array $pageInfo, ?int $colPos, ServerRequestInterface $request): array
    {
        return $wizardGroups;
    }

    /**
     * Turns the flat list of headers and items into tabs
     */
    protected function groupContentElements(array $wizardItems): array
    {
        $tabs = [];
        $tabKey = 'default';
        foreach ($wizardItems as $key => $wizardItem) {
            if (isset($wizardItem['header'])) {
                $tabKey = (string)$key;
                $tabs[$tabKey] ??= ['label' => $wizardItem['header'] ?: '-', 'items' => []];
                continue;
            }

            $contentType = $wizardItem['defaultValues']['CType'] ?? $wizardItem['tt_content_defValues']['CType'] ?? null;
            if (is_string($contentType) && $contentType !== '') {
                $wizardItem['contentType'] = $contentType;
                $wizardItem['filter'] = sprintf('table=tt_content CType=%s', $contentType);
            } else {
                $wizardItem['filter'] = 'table=tt_content';
            }
            $tabs[$tabKey] ??= ['label' => $tabKey, 'items' => []];
            $tabs[$tabKey]['items'][$key] = $wizardItem;
        }

        return $tabs;
    }

    /**
     * Content types can be removed from the wizard by TSconfig of the page
     * the wizard is built for, but they may be used elsewhere in the tree.
     */
    protected function appendContentTypesHavingNoWizardItem(array $tabs): array
    {
        $knownContentTypes = [];
        foreach ($tabs as $tab) {
            foreach ($tab['items'] as $item) {
                if (isset($item['contentType'])) {
                    $knownContentTypes[] = $item['contentType'];
                }
            }
        }

        $columnConfiguration = $GLOBALS['TCA']['tt_content']['columns']['CType']['config'] ?? [];
        foreach ($columnConfiguration['items'] ?? [] as $itemConfiguration) {
            $contentType = (string)($itemConfiguration['value'] ?? '');
            if ($contentType === '' || $contentType === '--div--' || in_array($contentType, $knownContentTypes, true)) {
                continue;
            }

            if (!$this->getBackendUser()->checkAuthMode('tt_content', 'CType', $contentType)) {
                continue;
            }

            $tabKey = (string)($itemConfiguration['group'] ?? '') ?: 'default';
            $tabs[$tabKey] ??= [
                'label' => $this->getLanguageService()->sL($columnConfiguration['itemGroups'][$tabKey] ?? '') ?: $tabKey,
                'items' => [],
            ];
            $tabs[$tabKey]['items'][$tabKey . '_' . $contentType] = [
                'title' => $this->getLanguageService()->sL($itemConfiguration['label'] ?? '') ?: $contentType,
                'iconIdentifier' => $this->createIconIdentifier($itemConfiguration['icon'] ?? ''),
                'contentType' => $contentType,
                'filter' => sprintf('table=tt_content CType=%s', $contentType),
            ];
        }

        return $tabs;
    }

    protected function getPageTypesTab(): array
    {
        $items = [];
        $backendUser = $this->getBackendUser();
        $usedPageTypes = $this->getUsedPageTypes();
        $typeIconClasses = $GLOBALS['TCA']['pages']['ctrl']['typeicon_classes'] ?? [];
        foreach ($GLOBALS['TCA']['pages']['columns']['doktype']['config']['items'] as $no => $pageTypeConfiguration) {
            if ($pageTypeConfiguration['value'] === '--div--') {
                continue;
            }
            if ($backendUser->isAdmin() || $backendUser->check('pagetypes_select', $pageTypeConfiguration['value'])) {
                $items['pagetypes_' . $no] = [
                    'title' => $this->getLanguageService()->sL($pageTypeConfiguration['label']),
                    'iconIdentifier' => $typeIconClasses[$pageTypeConfiguration['value']] ?? $typeIconClasses['default'] ?? '',
                    'filter' => sprintf('table=pages doktype=%d', $pageTypeConfiguration['value']),
                    'disabled' => !in_array($pageTypeConfiguration['value'], $usedPageTypes)
                ];
            }
        }

        return [
            'label' => $this->getLanguageService()->sL('LLL:EXT:core/Resources/Private/Language/locallang_tca.xlf:be_groups.pagetypes_select'),
            'items' => $items,
        ];
    }

    protected function getRecordsTab(): array
    {
        $items = [];
        $backendUser = $this->getBackendUser();
        foreach($GLOBALS['TCA'] as $tableName => $tableConfiguration) {
            if (($tableConfiguration['ctrl']['hideTable'] ?? false) === false &&
                (
                    $backendUser->isAdmin() ||
                    (
                        ($tableConfiguration['ctrl']['adminOnly'] ?? false) === false &&
                        $backendUser->check('tables_select', $tableName)
                    )
                )
            ) {
                $items['records_' . $tableName] = [
                    'title' => $this->getLanguageService()->sL($tableConfiguration['ctrl']['title'] ?? '') ?: $tableName,
                    'iconIdentifier' => $this->iconFactory->mapRecordTypeToIconIdentifier($tableName, [], $this->tcaSchemaFactory->get($tableName)),
                    'filter' => sprintf('table=%s', $tableName),
                    'disabled' => $this->areRecordsInTable($tableName) ? false : true
                ];
            }
        }

        return [
            'label' => $this->getLanguageService()->sL('LLL:EXT:pagetreefilter/Resources/Private/Language/locallang.xlf:wizard_tab_records'),
            'items' => $items,
        ];
    }

    protected function getUnknownContentTypesTab(array $unknownContentTypes): array
    {
        $items = [];
        foreach ($unknownContentTypes as $unknownContentType) {
            $items['unknown_' . $unknownContentType] = [
                'title' => $unknownContentType,
                'iconIdentifier' => 'default-not-found',
                'filter' => sprintf('table=tt_content CType=%s', $unknownContentType),
                'disabled' => false
            ];
        }

        // The template renders a translated label for "unknown"
        return [
            'label' => 'unknown',
            'items' => $items,
        ];
    }

    protected function getUsedPageTypes(): array
    {
        /** @var QueryBuilder $queryBuilder */
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $pageTypes = $queryBuilder
            ->select('doktype')
            ->from('pages')
            ->groupBy('doktype')
            ->executeQuery()
            ->fetchFirstColumn();

        return $pageTypes;
    }

    /**
     * @return string[]
     */
    protected function getUsedContentTypes(): array
    {
        /** @var QueryBuilder $queryBuilder */
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tt_content');
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $contentTypes = $queryBuilder
            ->select('CType')
            ->from('tt_content')
            ->groupBy('CType')
            ->executeQuery()
            ->fetchFirstColumn();

        return array_map('strval', $contentTypes);
    }

    protected function areRecordsInTable($tableName): bool
    {
        /** @var QueryBuilder $queryBuilder */
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($tableName);
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $oneRecord = $queryBuilder->select('*')
            ->from($tableName)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        return $oneRecord !== false;
    }

    protected function createIconIdentifier($iconPath): string
    {
        if ($iconPath === '' || strpos($iconPath, '/') === false) {
            return $iconPath;
        }

        $iconIdentifier = 'tx-pagetreefilter-plugin-' . sha1($iconPath);
        $provider = str_ends_with(strtolower($iconPath), '.svg') ? SvgIconProvider::class : BitmapIconProvider::class;
        $this->iconRegistry->registerIcon(
            $iconIdentifier,
            $provider,
            ['source' => $iconPath]
        );

        return $iconIdentifier;
    }

    public function injectIconRegistry(IconRegistry $iconRegistry)
    {
        $this->iconRegistry = $iconRegistry;
    }

    public function injectIconFactory(IconFactory $iconFactory)
    {
        $this->iconFactory = $iconFactory;
    }

    /**
     * Added for EXT:flux
     */
    public function getId()
    {
        return $this->id;
    }
}
