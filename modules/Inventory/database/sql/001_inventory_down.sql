DROP VIEW IF EXISTS inv_item_stock, inv_item_supplier_last_price, inv_item_substitutes_resolved;
DROP TABLE IF EXISTS
    inv_item_search, inv_stock_movements, inv_stock_levels, inv_storage_locations, inv_warehouses,
    inv_supplier_prices, inv_item_suppliers, inv_suppliers,
    inv_item_files, inv_item_substitutes, inv_item_attribute_values, inv_items,
    inv_field_layouts, inv_attribute_assignments, inv_attribute_options, inv_attribute_definitions,
    inv_categories, inv_sections, inv_label_templates, inv_units,
    inv_packing_types, inv_mounting_types, inv_packages, inv_manufacturers CASCADE;
DROP SEQUENCE IF EXISTS inv_item_code_seq;
DROP FUNCTION IF EXISTS inv_search_trigger(), inv_refresh_item_search(bigint), erp_search_normalize(text),
    inv_apply_stock_movement(), inv_item_guard(), inv_item_assign_code(),
    inv_category_cascade_path(), inv_category_set_path();
