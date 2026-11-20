<?php

namespace Drupal\culturefeed_search\Plugin\Block;

/**
 * Defines a block that depends on a Culturefeed search page service.
 */
interface SearchPageBlockInterface {

  /**
   * Executes the underlying search, if it has not been executed yet.
   *
   * Display builders that render blocks lazily (for example through
   * #lazy_builder placeholders rendered in separate fibers) should call this
   * before handing the block over for rendering. This guarantees that the
   * search is fully completed before any block reads its result.
   */
  public function prepareSearch(): void;

}
