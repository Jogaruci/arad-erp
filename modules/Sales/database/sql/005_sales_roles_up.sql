-- Salespeople do not see Inventory by default (they get a view of finished products later).
-- Only the default roles change; an administrator can still give Inventory to a person or a role.
DELETE FROM role_permission rp
 USING roles r, permissions p
 WHERE rp.role_id = r.id AND rp.permission_id = p.id
   AND r.code IN ('sales', 'sales_manager')
   AND p.code IN ('inventory.item.view', 'inventory.stock.view');
