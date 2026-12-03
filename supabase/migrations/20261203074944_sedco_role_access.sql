BEGIN;

CREATE SCHEMA sts_private;
REVOKE ALL ON SCHEMA sts_private FROM PUBLIC, anon, authenticated;
GRANT USAGE ON SCHEMA sts_private TO authenticated;

-- Keep the caller's active profile lookup outside the exposed API schema.
ALTER FUNCTION public.sts_current_role() SET SCHEMA sts_private;
ALTER FUNCTION public.sts_is_custodian() SET SCHEMA sts_private;
CREATE OR REPLACE FUNCTION sts_private.sts_is_custodian()
RETURNS boolean LANGUAGE sql STABLE SECURITY INVOKER SET search_path = ''
AS $$
  SELECT COALESCE(sts_private.sts_current_role() IN ('admin', 'training_section'), false);
$$;
REVOKE ALL ON FUNCTION sts_private.sts_current_role(), sts_private.sts_is_custodian()
  FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION sts_private.sts_current_role(), sts_private.sts_is_custodian()
  TO authenticated;

-- Apply the same read-only privileges on projects with either set of API defaults.
-- A valid Auth session by itself does not establish active STS membership.
DO $$
DECLARE
  relation_name text;
BEGIN
  FOREACH relation_name IN ARRAY ARRAY[
    'sts_profiles', 'sts_departments', 'sts_applications', 'sts_application_reviews',
    'sts_application_drafts', 'sts_application_versions', 'sts_application_attachments',
    'sts_calendar_events', 'sts_notifications'
  ] LOOP
    EXECUTE format('REVOKE ALL ON public.%I FROM PUBLIC, anon, authenticated', relation_name);
    EXECUTE format('GRANT SELECT ON public.%I TO authenticated', relation_name);
    EXECUTE format(
      'CREATE POLICY sts_active_member ON public.%I AS RESTRICTIVE FOR SELECT TO authenticated
       USING ((SELECT sts_private.sts_current_role()) IS NOT NULL)', relation_name
    );
  END LOOP;
END;
$$;
REVOKE ALL ON public.sts_audit_logs, public.sts_system_settings, public.sts_email_queue
  FROM PUBLIC, anon, authenticated;
REVOKE ALL ON SEQUENCE public.sts_departments_id_seq FROM PUBLIC, anon, authenticated;

DROP POLICY sts_drafts_owner_or_custodian_read ON public.sts_application_drafts;
CREATE POLICY sts_drafts_owner_read ON public.sts_application_drafts FOR SELECT TO authenticated
  USING (applicant_id = (SELECT auth.uid()) AND (
    (form_type IN ('BPL', 'PKK') AND (SELECT sts_private.sts_current_role()) <> 'finance')
    OR (form_type = 'TEA' AND (SELECT sts_private.sts_current_role()) IN ('head_of_department','head_of_division'))
  ));

-- Full review rows follow the application's owner/oversight policy. The history
-- projection below serves reviewers who have partial access to another person's BPL.
DROP POLICY sts_reviews_owner_or_custodian_read ON public.sts_application_reviews;
CREATE POLICY sts_reviews_full_application_read ON public.sts_application_reviews
  FOR SELECT TO authenticated USING (
    EXISTS (SELECT 1 FROM public.sts_applications a WHERE a.id = application_id)
  );

-- The two projections cross application RLS only to return the caller's allowed
-- queue/history columns. Identity, role and department come from the active profile.
CREATE FUNCTION sts_private.review_items(history_only boolean)
RETURNS TABLE (
  application_id uuid, application_no text, title text, department text,
  applicant_name text, stage text, review_id uuid, decision text, note text, event_time timestamptz
)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = ''
AS $$
  WITH scoped_bpl AS NOT MATERIALIZED (
    SELECT a.id, a.application_no, a.title, a.department, a.applicant_id, a.current_stage,
           a.status, a.submitted_at, applicant.fullname AS applicant_name,
           applicant.role AS applicant_role, viewer.id AS viewer_id, viewer.role AS viewer_role
    FROM public.sts_profiles viewer
    JOIN public.sts_applications a ON a.form_type = 'BPL'
    JOIN public.sts_profiles applicant ON applicant.id = a.applicant_id
    WHERE viewer.id = (SELECT auth.uid()) AND viewer.is_active
      AND viewer.role IN ('admin', 'training_section', 'head_of_department', 'head_of_division',
                          'general_manager', 'pengerusi_besar', 'finance')
      AND (viewer.role NOT IN ('head_of_department', 'head_of_division')
        OR a.assigned_hod_id = viewer.id
        OR (a.assigned_hod_id IS NULL AND NULLIF(trim(a.department), '') IS NOT NULL
            AND lower(trim(a.department)) = lower(trim(viewer.department))))
  )
  SELECT a.id, a.application_no, a.title, a.department, a.applicant_name,
         a.current_stage, NULL::uuid, NULL::text, NULL::text, a.submitted_at
  FROM scoped_bpl a
  WHERE NOT history_only AND a.status = 'pending' AND a.applicant_id <> a.viewer_id
    AND CASE a.viewer_role
      WHEN 'admin' THEN a.applicant_role <> 'training_section'
                        OR a.current_stage NOT IN ('training', 'training_final')
      WHEN 'training_section' THEN a.current_stage IN ('training', 'training_final')
      WHEN 'head_of_department' THEN a.current_stage = 'hod'
      WHEN 'head_of_division' THEN a.current_stage = 'hod'
      WHEN 'general_manager' THEN a.current_stage = 'gm'
      WHEN 'pengerusi_besar' THEN a.current_stage = 'chairman'
      ELSE false
    END
    AND a.current_stage = (
      SELECT required.stage
      FROM (VALUES (1, 'training'), (2, 'hod'), (3, 'gm'), (4, 'chairman'), (5, 'training_final'))
        AS required(position, stage)
      WHERE NOT (
        (required.stage = 'hod' AND a.applicant_role IN
          ('head_of_department', 'head_of_division', 'general_manager', 'pengerusi_besar'))
        OR (required.stage = 'gm' AND a.applicant_role IN ('general_manager', 'pengerusi_besar'))
        OR (required.stage = 'chairman' AND a.applicant_role = 'pengerusi_besar')
      )
      AND NOT EXISTS (
        SELECT 1 FROM public.sts_application_reviews r
        WHERE r.application_id = a.id AND r.review_stage = required.stage AND r.decision = 'approved'
      )
      ORDER BY required.position LIMIT 1
    )
  UNION ALL
  SELECT a.id, a.application_no, a.title, a.department, a.applicant_name,
         r.review_stage, r.id, r.decision, r.note, r.reviewed_at
  FROM scoped_bpl a
  JOIN public.sts_application_reviews r ON r.application_id = a.id
  WHERE history_only AND (a.viewer_role IN ('admin', 'training_section') OR r.reviewer_id = a.viewer_id);
$$;
REVOKE ALL ON FUNCTION sts_private.review_items(boolean) FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION sts_private.review_items(boolean) TO authenticated;

CREATE VIEW public.sts_review_queue WITH (security_invoker = true) AS
  SELECT application_id, application_no, title, department, applicant_name, stage, event_time AS submitted_at
  FROM sts_private.review_items(false);
CREATE VIEW public.sts_review_history WITH (security_invoker = true) AS
  SELECT review_id, application_id, application_no, title, department, applicant_name,
         stage, decision, note, event_time AS reviewed_at
  FROM sts_private.review_items(true);
REVOKE ALL ON public.sts_review_queue, public.sts_review_history FROM PUBLIC, anon, authenticated;
GRANT SELECT ON public.sts_review_queue, public.sts_review_history TO authenticated;

COMMIT;
