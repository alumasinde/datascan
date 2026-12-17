-- Deleting a draft snapshot that was never published (for example a file loaded under the
-- wrong date). Published and withdrawn snapshots can never be deleted: history stays.
INSERT INTO permissions (code, name, group_name) VALUES
    ('snapshots.delete_draft', 'Delete a draft snapshot that was never published', 'Snapshots');

INSERT INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'snapshots.delete_draft'
    WHERE r.slug IN ('super-admin', 'data-manager');
