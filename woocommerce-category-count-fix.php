<?php

declare(strict_types=1);

/**
 * Plugin Name: WooCommerce Category Count Fix
 * Plugin URI:  https://github.com/renzojohnson/woocommerce-category-count-fix
 * Description: Fixes incorrect product category counts when moving subcategories between parents. Addresses WooCommerce issue #25491 — open since 2020.
 * Version:     1.0.0
 * Author:      Renzo Johnson
 * Author URI:  https://renzojohnson.com
 * License:     GPL-2.0-or-later
 * Requires at least: 6.0
 * Requires PHP: 8.1
 *
 * @see     https://github.com/woocommerce/woocommerce/issues/25491
 * @package WooCommerce_Category_Count_Fix
 */

namespace WooCommerce\CategoryCountFix;

defined('ABSPATH') || exit;

add_action('woocommerce_loaded', static function (): void {
    Plugin::boot();
});

final class Plugin
{
    private const VERSION = '1.0.0';
    private const TAXONOMY = 'product_cat';

    private static ?self $instance = null;

    /** @var array<int, int> Old parent snapshots keyed by term_id. */
    private array $oldParents = [];

    /** @var array<int, true> Term IDs pending recount, collected for batching. */
    private array $pendingRecount = [];

    /** Whether the shutdown recount has been scheduled. */
    private bool $shutdownScheduled = false;

    public static function boot(): void
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
    }

    private function __construct()
    {
        // Pre-edit: snapshot old parent before the term is updated.
        add_action('edit_' . self::TAXONOMY, [$this, 'snapshotOldParent'], 5, 2);

        // Post-edit: recount old parent chain + new parent chain + edited term.
        add_action('edited_' . self::TAXONOMY, [$this, 'recountOnCategoryEdit'], 15, 3);

        // Deletion: recount former parent chain.
        add_action('delete_' . self::TAXONOMY, [$this, 'recountOnCategoryDelete'], 10, 4);
    }

    /**
     * Snapshot the old parent before a product_cat is updated.
     *
     * Fires on `edit_{taxonomy}` — before the database write.
     * This lets us recount the OLD parent chain after the edit completes.
     */
    public function snapshotOldParent(int $term_id, int $tt_id): void
    {
        if (isset($this->oldParents[$term_id])) {
            return;
        }

        $term = get_term($term_id, self::TAXONOMY);
        if ($term instanceof \WP_Term) {
            $this->oldParents[$term_id] = (int) $term->parent;
        }
    }

    /**
     * Recount affected categories after a product_cat is edited.
     *
     * Fires on `edited_{taxonomy}` — after the database write.
     * Recounts: edited term + new parent chain + old parent chain.
     */
    public function recountOnCategoryEdit(int $term_id, int $tt_id, array $args = []): void
    {
        // Queue the edited term + new ancestors.
        $this->queueTermAndAncestors($term_id);

        // Queue the old parent chain if it differs from the new one.
        $oldParent = $this->oldParents[$term_id] ?? 0;
        unset($this->oldParents[$term_id]);

        if ($oldParent > 0) {
            $this->queueTermAndAncestors($oldParent);
        }

        $this->scheduleRecount();
    }

    /**
     * Recount affected categories when a product_cat is deleted.
     *
     * After deletion, orphaned children may have been re-parented by WordPress.
     * Recount the deleted term's former parent chain.
     */
    public function recountOnCategoryDelete(
        int $term_id,
        int $tt_id,
        mixed $deleted_term,
        array $object_ids
    ): void {
        if (!$deleted_term instanceof \WP_Term) {
            return;
        }

        $parent_id = (int) $deleted_term->parent;
        if ($parent_id > 0) {
            $this->queueTermAndAncestors($parent_id);
            $this->scheduleRecount();
        }
    }

    /**
     * Add a term and all its ancestors to the pending recount queue.
     */
    private function queueTermAndAncestors(int $term_id): void
    {
        $this->pendingRecount[$term_id] = true;

        $ancestors = get_ancestors($term_id, self::TAXONOMY, 'taxonomy');
        if (is_array($ancestors)) {
            foreach ($ancestors as $ancestor_id) {
                $this->pendingRecount[$ancestor_id] = true;
            }
        }
    }

    /**
     * Schedule a single batched recount on shutdown.
     *
     * Prevents redundant recount queries when multiple categories are edited
     * in the same request (bulk edits, imports, REST batch).
     */
    private function scheduleRecount(): void
    {
        if ($this->shutdownScheduled) {
            return;
        }

        $this->shutdownScheduled = true;
        add_action('shutdown', [$this, 'executeRecount'], 0);
    }

    /**
     * Execute the batched recount for all queued term IDs.
     *
     * Uses WooCommerce's own _wc_term_recount() which handles:
     * - Hierarchical counting (parent includes children)
     * - Visibility exclusions (hidden, out-of-stock if configured)
     * - Transient cache clearing (wc_term_counts)
     */
    public function executeRecount(): void
    {
        if (empty($this->pendingRecount)) {
            return;
        }

        if (!function_exists('_wc_term_recount')) {
            return;
        }

        $taxonomy = get_taxonomy(self::TAXONOMY);
        if (!$taxonomy) {
            return;
        }

        // Build the terms array keyed by term_id.
        // With $terms_are_term_taxonomy_ids = false, _wc_term_recount()
        // uses array_keys() to get term IDs. Values are unused.
        $terms = [];
        foreach (array_keys($this->pendingRecount) as $id) {
            $t = get_term((int) $id, self::TAXONOMY);
            if ($t instanceof \WP_Term) {
                $terms[$t->term_id] = 0;
            }
        }

        if (empty($terms)) {
            $this->pendingRecount = [];
            return;
        }

        _wc_term_recount($terms, $taxonomy, true, false);

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info(
                sprintf(
                    'Category counts recalculated for term_ids: %s',
                    implode(', ', array_keys($terms))
                ),
                ['source' => 'category-count-fix']
            );
        }

        $this->pendingRecount = [];
    }
}
