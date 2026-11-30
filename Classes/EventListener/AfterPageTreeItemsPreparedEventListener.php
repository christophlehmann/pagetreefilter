<?php
declare(strict_types=1);

namespace Lemming\PageTreeFilter\EventListener;

use Lemming\PageTreeFilter\Filter\FilterState;
use TYPO3\CMS\Backend\Controller\Event\AfterPageTreeItemsPreparedEvent;
use TYPO3\CMS\Backend\Dto\Tree\Label\Label;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Localization\LanguageService;

final class AfterPageTreeItemsPreparedEventListener
{
    public function __construct(
        private readonly FilterState $filterState,
    ) {}

    #[AsEventListener(identifier: 'pagetreefilter/labels')]
    public function __invoke(AfterPageTreeItemsPreparedEvent $event): void
    {
        $items = $event->getItems();
        if ($this->filterState->erroneous) {
            $rootItem = reset($items);
            if ($rootItem === false) {
                return;
            }
            $rootItem['name'] = sprintf('❌ %s', $this->getLanguageService()->sL('LLL:EXT:pagetreefilter/Resources/Private/Language/locallang.xlf:filter_error'));
            $event->setItems([$rootItem]);
            return;
        }

        if ($this->filterState->pageUids === []) {
            return;
        }

        $label = $this->getLanguageService()->sL('LLL:EXT:pagetreefilter/Resources/Private/Language/locallang.xlf:result_item_label');
        foreach ($items as $key => $element) {
            if (in_array((int)$element['identifier'], $this->filterState->pageUids, true)) {
                $items[$key]['labels'][] = new Label(
                    label: $label,
                    color: '#6daae0',
                    priority: 100,
                    inheritByChildren: false,
                );
            }
        }
        $event->setItems($items);
    }

    private function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
