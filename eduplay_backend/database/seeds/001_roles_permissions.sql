-- Seed 001: Admin Roles, Permissions, and Role-Permission Mappings

INSERT IGNORE INTO roles (id, slug, name, description, is_system) VALUES
(1, 'super_admin', 'Super Admin', 'Full platform administration, security, roles, and system configuration', 1),
(2, 'content_editor', 'Content Editor', 'Create and edit subjects, topics, stages, and draft questions', 1),
(3, 'content_reviewer', 'Content Reviewer', 'Review, approve, publish, and reject questions and content reports', 1),
(4, 'student_support_manager', 'Student Support Manager', 'Manage student support tickets, guardian consent checks, and privacy requests', 1),
(5, 'certificate_approver', 'Certificate Approver', 'Verify eligibility and approve or revoke NGO appreciation certificates', 1),
(6, 'medal_manager', 'Medal Manager', 'Manage medal inventory, verification, address collection, and shipments', 1),
(7, 'analytics_viewer', 'Analytics Viewer', 'Read-only access to aggregated platform and educational analytics', 1);

INSERT IGNORE INTO permissions (id, slug, name, module) VALUES
(1, 'overview.view', 'View Admin Overview', 'overview'),
(2, 'students.manage', 'Manage Students & Guardians', 'students'),
(3, 'roles.manage', 'Manage Roles & Permissions', 'roles'),
(4, 'content.edit', 'Edit Subjects, Stages & Questions', 'content'),
(5, 'content.review', 'Review & Publish Questions', 'content'),
(6, 'rooms.manage', 'Manage Multiplayer Rooms & Matches', 'multiplayer'),
(7, 'tokens.adjust', 'Adjust Token Ledger (Compensating)', 'tokens'),
(8, 'achievements.manage', 'Manage Achievements & Cosmetics', 'achievements'),
(9, 'certificates.approve', 'Approve & Revoke Certificates', 'certificates'),
(10, 'medals.manage', 'Manage Medal Claims & Shipments', 'medals'),
(11, 'ngo.manage', 'Manage NGO Profile & Signatories', 'ngo'),
(12, 'cms.manage', 'Manage Website CMS & Announcements', 'cms'),
(13, 'support.manage', 'Manage Support Tickets & Reports', 'support'),
(14, 'privacy.manage', 'Manage Privacy Requests & Legal Docs', 'privacy'),
(15, 'analytics.view', 'View Analytics & Exports', 'analytics'),
(16, 'security.manage', 'View Audit Logs, Security & Backups', 'security'),
(17, 'settings.manage', 'Manage System Configuration', 'settings');

-- Super Admin gets all permissions
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT 1, id FROM permissions;

-- Content Editor
INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES
(2, 1), (2, 4), (2, 12);

-- Content Reviewer
INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES
(3, 1), (3, 4), (3, 5), (3, 13);

-- Student Support Manager
INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES
(4, 1), (4, 2), (4, 13), (4, 14);

-- Certificate Approver
INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES
(5, 1), (5, 9), (5, 11);

-- Medal Manager
INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES
(6, 1), (6, 10);

-- Analytics Viewer
INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES
(7, 1), (7, 15);
