<?php

namespace Drupal\culturefeed_search;

use CultuurNet\SearchV3\Parameter\Facet;
use CultuurNet\SearchV3\Parameter\Query;
use CultuurNet\SearchV3\Parameter\Regions;
use CultuurNet\SearchV3\Parameter\TermIds;
use CultuurNet\SearchV3\SearchQuery;
use CultuurNet\SearchV3\SearchQueryInterface;
use CultuurNet\SearchV3\ValueObjects\PagedCollection;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\culturefeed_search\Event\SearchPagePrepareFacetsEvent;
use Drupal\culturefeed_search\Event\SearchPageServiceExecuteEvent;
use Drupal\culturefeed_search\Facet\Facet as DrupalCulturefeedSearchFacet;
use Drupal\culturefeed_search_api\DrupalCulturefeedSearchClientInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Abstract class for a central Culturefeed search page service.
 *
 * The search page service is an intermediate service
 * for performing a search and requesting details about the performed search.
 * It ensures all blocks requesting details about a search
 * get the same fully loaded search information.
 */
abstract class AbstractCulturefeedSearchPageService implements SearchPageServiceInterface {

  use StringTranslationTrait;

  /**
   * Current request.
   *
   * @var null|\Symfony\Component\HttpFoundation\Request
   */
  protected ?Request $currentRequest;

  /**
   * The search query.
   *
   * @var \CultuurNet\SearchV3\SearchQueryInterface
   */
  protected SearchQueryInterface $searchQuery;

  /**
   * The search result.
   *
   * @var \CultuurNet\SearchV3\ValueObjects\PagedCollection
   */
  protected PagedCollection $searchResult;

  /**
   * The number of items per page.
   *
   * @var int
   */
  protected int $itemsPerPage = 20;

  /**
   * Indicates if a search has been performed.
   *
   * @var bool
   */
  protected bool $searched = FALSE;

  /**
   * Indicates if the search failed.
   *
   * @var bool
   */
  protected bool $searchFailed = FALSE;

  /**
   * The facets.
   *
   * @var ?\Drupal\culturefeed_search\Facet\Facet[]
   */
  protected ?array $facets = NULL;

  /**
   * AbstractCulturefeedSearchPageService constructor.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The current request stack.
   * @param \Drupal\culturefeed_search_api\DrupalCulturefeedSearchClientInterface $searchClient
   *   The Culturefeed search client.
   * @param \Drupal\culturefeed_search\FacetHelper $facetHelper
   *   Facet helper service.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Drupal\Core\Pager\PagerManagerInterface $pagerManager
   *   The Pager manager service.
   */
  public function __construct(
    RequestStack $requestStack,
    protected readonly DrupalCulturefeedSearchClientInterface $searchClient,
    protected readonly FacetHelper $facetHelper,
    protected readonly EventDispatcherInterface $eventDispatcher,
    protected readonly PagerManagerInterface $pagerManager,
  ) {
    $this->currentRequest = $requestStack->getCurrentRequest();

    // Initialize with an empty search query and search result.
    $this->searchQuery = new SearchQuery(TRUE);
    $this->searchResult = new PagedCollection();
  }

  /**
   * Check if a search has been executed.
   *
   * @return bool
   *   TRUE if the search was executed.
   */
  protected function hasSearched(): bool {
    return $this->searched;
  }

  /**
   * Change the search flag.
   *
   * @param bool $searched
   *   TRUE to indicate a search was executed.
   */
  protected function setSearched(bool $searched = TRUE): void {
    $this->searched = $searched;
  }

  /**
   * Execute the search and set the search result.
   */
  protected function execute(): void {
    // Set the "searched" flag before executing, so a re-entrant call can never
    // execute the query a second time or alter the query while it is running.
    $this->setSearched();

    try {
      // Build the search query.
      $this->searchQuery->setStart($this->pagerManager->findPage() * $this->itemsPerPage);
      $this->searchQuery->setLimit($this->itemsPerPage);

      // Set API search parameters according to query parameters.
      $this->setSearchParameters($this->currentRequest?->query->all() ?? []);

      // Allow others to alter the query before execution.
      $this->eventDispatcher->dispatch(new SearchPageServiceExecuteEvent($this->searchQuery), SearchPageServiceExecuteEvent::EXECUTE);

      // Add hard-coded facet types.
      $this->addFacets();

      // Execute the query.
      $this->executeQuery();
    }
    catch (\Exception $e) {
      $this->markAsFailed();
    }

    // Set the "searched" flag.
    $this->setSearched();
  }

  /**
   * Execute the search query.
   */
  protected function executeQuery(): void {}

  /**
   * Perform a search if no search has been done yet.
   */
  protected function search(): void {
    if (!$this->hasSearched()) {
      $this->execute();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function prepare(): void {
    $this->search();
  }

  /**
   * Set API search parameters according to query parameters.
   *
   * @param array $params
   *   The search params.
   */
  protected function setSearchParameters(array $params): void {
    // Set the search query parameters.
    if (!empty($params['q'])) {
      $this->searchQuery->addParameter(new Query($params['q']));
    }

    if (!empty($params['organiser'])) {
      // OrganizerId parameter not working at time of writing.
      $this->searchQuery->addParameter(new Query('organizer.id:' . $params['organiser']));
    }

    // Parameter mapping.
    $parameters = [
      'regions' => Regions::class,
      'types' => TermIds::class,
      'facilities' => TermIds::class,
      'themes' => TermIds::class,
    ];

    foreach ($parameters as $id => $class) {
      // Add the region parameters.
      $parameterValues = $this->currentRequest?->query->all()[$id] ?? NULL;
      if ($parameterValues !== NULL) {
        if (!is_array($parameterValues)) {
          $parameterValues = [$parameterValues => $parameterValues];
        }

        foreach ($parameterValues as $parameterValue => $parameterLabel) {
          $this->searchQuery->addParameter(new $class($parameterValue));
        }
      }
    }
  }

  /**
   * Add the needed facets to the search query.
   */
  protected function addFacets(): void {
    $this->searchQuery->addParameter(new Facet('regions'));
    $this->searchQuery->addParameter(new Facet('types'));
    $this->searchQuery->addParameter(new Facet('facilities'));
    $this->searchQuery->addParameter(new Facet('themes'));
  }

  /**
   * {@inheritdoc}
   */
  public function getSearchResultItems(): array {
    $this->search();
    return $this->searchResult->getMember()?->getItems() ?? [];
  }

  /**
   * {@inheritdoc}
   */
  public function getSearchResult(): PagedCollection {
    $this->search();
    return $this->searchResult;
  }

  /**
   * {@inheritdoc}
   */
  public function getTotalResults(): int {
    $this->search();
    return $this->searchResult->getTotalItems() ?? 0;
  }

  /**
   * {@inheritdoc}
   */
  public function getItemsPerPage(): int {
    return $this->itemsPerPage;
  }

  /**
   * {@inheritdoc}
   */
  public function markAsFailed(): void {
    $this->searchFailed = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function searchHasFailed(): bool {
    return $this->searchFailed;
  }

  /**
   * {@inheritdoc}
   */
  public function getSearchQuery(): SearchQueryInterface {
    return $this->searchQuery;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentPage(): int {
    return (int) $this->currentRequest?->query->get('page', 0);
  }

  /**
   * {@inheritdoc}
   */
  public function getFacets($facetId = NULL): NULL|array|DrupalCulturefeedSearchFacet {
    if ($this->facets === NULL) {
      // Perform a search.
      $this->search();

      // Parse the resulting facets into generic facets and buckets.
      $this->facets = !empty($this->searchResult->getFacets()) ? $this->facetHelper->buildFacetsFromResult($this->searchResult->getFacets()) : [];

      // Set the active buckets.
      /** @var \Drupal\culturefeed_search\Facet\Facet $facet */
      foreach ($this->facets as $facet) {
        $queryParams = $this->currentRequest?->query->all()[$facet->getId()] ?? [];

        // We accept both arrays and plain values.
        if (!is_array($queryParams)) {
          $queryParams = [$queryParams => $queryParams];
        }

        $facet->setActiveBuckets($queryParams);
      }

      // Allow other modules/scripts to react to the facets being prepared.
      /** @var \Drupal\culturefeed_search\Event\SearchPagePrepareFacetsEvent $event */
      $event = $this->eventDispatcher->dispatch(new SearchPagePrepareFacetsEvent($this->facets), SearchPagePrepareFacetsEvent::PREPARE);
      $this->facets = $event->getFacets();
    }

    return !empty($facetId) ? $this->facets[$facetId] ?? NULL : $this->facets;
  }

}
