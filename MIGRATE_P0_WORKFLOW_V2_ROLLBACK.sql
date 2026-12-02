-- Revert active routing after restoring the previous PHP code.
-- Select the STS database and take a backup before importing.
-- Keep both ENUM values so historical Training Final reviews remain intact.
START TRANSACTION;
UPDATE applications
SET current_stage = 'finance', sla_due_at = DATE_ADD(NOW(), INTERVAL 3 DAY)
WHERE form_type = 'BPL' AND status IN ('pending', 'correction')
  AND current_stage = 'training_final';
COMMIT;
SELECT COUNT(*) AS preserved_training_final_reviews
FROM application_reviews WHERE review_stage = 'training_final';
