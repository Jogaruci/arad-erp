INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id FROM roles r, permissions p
 WHERE r.code IN ('sales', 'sales_manager') AND p.code IN ('inventory.item.view', 'inventory.stock.view')
ON CONFLICT DO NOTHING;
