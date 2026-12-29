-- Read-only audit for the existing DOL MOU schema. Run against the intended database.
SELECT DATABASE() AS database_name, COUNT(*) AS agencies FROM agencies;

-- Resolve legacy defaults using the same rules as agencyRole() in src/Auth.php.
WITH offices AS (
    SELECT id,code,name,type,district,active,email_verified,
           COALESCE(agency_role, CASE
             WHEN code='DOL15' AND type='land' THEN 'sender'
             WHEN code<>'DOL15' AND type<>'land' THEN 'receiver'
           END) AS effective_role
    FROM agencies
)
SELECT a.id,a.code,a.name,a.type,a.district,a.active,a.effective_role,a.email_verified,
       COUNT(u.id) AS staff,
       SUM(CASE WHEN a.active=1 AND u.active=1 AND u.role=a.effective_role THEN 1 ELSE 0 END) AS eligible_staff,
       SUM(CASE WHEN u.id IS NOT NULL AND NOT (u.role <=> a.effective_role) THEN 1 ELSE 0 END) AS role_conflicts,
       (SELECT COUNT(*) FROM tickets WHERE sender_id=a.id) AS sent,
       (SELECT COUNT(*) FROM tickets WHERE receiver_id=a.id) AS received,
       (SELECT COUNT(*) FROM mail_queue WHERE agency_id=a.id AND state='pending') AS pending_mail
FROM offices a LEFT JOIN users u ON u.agency_id=a.id AND u.role<>'admin'
GROUP BY a.id,a.code,a.name,a.type,a.district,a.active,a.effective_role,a.email_verified
ORDER BY a.id;

-- A name match is only a candidate, never authorization to merge.
SELECT TRIM(name) AS candidate, GROUP_CONCAT(id ORDER BY id) AS agency_ids
FROM agencies GROUP BY TRIM(name) HAVING COUNT(*)>1;

-- Baseline for checking that migration preserves work and account history.
SELECT (SELECT COUNT(*) FROM users) AS accounts,
       (SELECT COUNT(*) FROM tickets) AS tickets,
       (SELECT COUNT(*) FROM messages) AS messages,
       (SELECT COUNT(*) FROM events) AS events,
       (SELECT COUNT(*) FROM ratings) AS ratings,
       (SELECT COUNT(*) FROM mail_queue) AS mail,
       (SELECT COUNT(*) FROM push_subscriptions) AS devices;
