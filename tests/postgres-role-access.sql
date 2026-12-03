BEGIN;
DO $$
BEGIN
  IF current_database() <> 'sts_role_test' THEN
    RAISE EXCEPTION 'Use the disposable sts_role_test database';
  END IF;
END;
$$;
CREATE FUNCTION pg_temp.fixture_id(n integer) RETURNS uuid LANGUAGE sql IMMUTABLE AS $$
  SELECT ('00000000-0000-4000-8000-' || lpad(n::text, 12, '0'))::uuid;
$$;
INSERT INTO auth.users SELECT pg_temp.fixture_id(n) FROM generate_series(1, 13) n;
INSERT INTO public.sts_profiles (id, fullname, email, department, role, is_active)
SELECT pg_temp.fixture_id(n), 'Fixture ' || n, n || '@example.invalid', dept, role, n <> 11
FROM (VALUES (1,'admin','Ops'), (2,'training_section','Training'), (3,'training_section','Training'),
             (4,'staff','Ops'), (5,'staff','HR'), (6,'head_of_department','Ops'),
             (7,'head_of_division','HR'), (8,'general_manager','Management'),
             (9,'pengerusi_besar','Management'), (10,'finance','Finance'),
             (11,'staff','Ops'), (13,'finance','Finance')) p(n,role,dept);
-- Account 12 has an Auth identity but no STS profile.
INSERT INTO public.sts_applications
  (id, application_no, applicant_id, form_type, title, status, current_stage, department, assigned_hod_id, payload)
SELECT pg_temp.fixture_id(id), ref, pg_temp.fixture_id(owner_id), form, ref, status, stage, dept,
       pg_temp.fixture_id(hod), '{"tt_bahagian":"fixture signature"}'::jsonb
FROM (VALUES
  (101,'T-STAFF',    4,'BPL','pending',   'training',      'Ops',          NULL::int),
  (102,'T-PEER',     2,'BPL','pending',   'training',      'Training',     NULL),
  (103,'H-ASSIGNED', 4,'BPL','pending',   'hod',           'Ops',          6),
  (104,'H-MATCH',    5,'BPL','pending',   'hod',           '  hR ',        NULL),
  (105,'H-OVERRIDE', 5,'BPL','pending',   'hod',           'Ops',          7),
  (106,'G-READY',    6,'BPL','pending',   'gm',            'Ops',          NULL),
  (107,'G-EARLY',    4,'BPL','pending',   'gm',            'Ops',          NULL),
  (108,'C-READY',    8,'BPL','pending',   'chairman',      'Management',   NULL),
  (109,'F-PEER',     2,'BPL','pending',   'training_final','Ops',          6),
  (110,'X-LEGACY',   5,'BPL','approved',  'completed',     'Ops',          6),
  (111,'PKK-OWN',    4,'PKK','approved',  'completed',     'Ops',          NULL),
  (112,'TEA-OWN',    6,'TEA','approved',  'completed',     'Ops',          NULL),
  (113,'INACTIVE',  11,'BPL','cancelled', 'training',      'Ops',          NULL),
  (114,'F-CHAIR',    9,'BPL','pending',   'training_final','Management',   NULL),
  (115,'FIN-OWN',   10,'BPL','approved',  'completed',     'Finance',      NULL),
  (116,'CORRECTION', 4,'BPL','correction','gm',            'Ops',          NULL)
) a(id,ref,owner_id,form,status,stage,dept,hod);
INSERT INTO public.sts_application_reviews (application_id, reviewer_id, review_stage, decision, note)
SELECT pg_temp.fixture_id(app), pg_temp.fixture_id(actor), stage, 'approved', 'Decision for ' || stage
FROM (VALUES (103,3,'training'), (104,3,'training'), (105,3,'training'), (106,2,'training'),
             (108,2,'training'), (109,3,'training'), (109,6,'hod'), (109,8,'gm'), (109,9,'chairman'),
             (110,3,'training'), (110,7,'hod'), (110,8,'gm'), (110,10,'finance'),
             (114,3,'training'), (115,13,'finance')) r(app,actor,stage);
INSERT INTO public.sts_departments (name) VALUES ('Ops');
INSERT INTO public.sts_calendar_events (title,event_date) VALUES ('Team event', CURRENT_DATE);
INSERT INTO public.sts_application_drafts (applicant_id,form_type)
SELECT pg_temp.fixture_id(n), form FROM (VALUES (2,'BPL'),(4,'BPL'),(4,'TEA'),(6,'TEA'),(10,'BPL'),(11,'BPL')) f(n,form);
INSERT INTO public.sts_notifications (user_id,title,message)
SELECT pg_temp.fixture_id(n), 'Notice', 'Fixture' FROM (VALUES (2),(4),(11)) f(n);
INSERT INTO public.sts_application_versions (application_id,event_type,payload)
SELECT pg_temp.fixture_id(n), 'submitted', '{}'::jsonb FROM (VALUES (101),(113)) f(n);
INSERT INTO public.sts_application_attachments (application_id,uploaded_by,original_name,storage_path,mime_type)
SELECT pg_temp.fixture_id(n), pg_temp.fixture_id(u), 'fixture.txt', n || '/fixture', 'text/plain'
FROM (VALUES (101,4),(113,11)) f(n,u);

CREATE FUNCTION pg_temp.expect(ok boolean, label text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
  IF ok IS DISTINCT FROM true THEN RAISE EXCEPTION 'Failed: %', label; END IF;
END;
$$;
CREATE FUNCTION pg_temp.sign_in(account integer) RETURNS void LANGUAGE sql AS $$
  SELECT set_config('request.jwt.claims', json_build_object('sub', pg_temp.fixture_id(account))::text, true);
$$;
CREATE FUNCTION pg_temp.check_account(account integer, raw_count integer, expected_queue text[])
RETURNS void LANGUAGE plpgsql SECURITY INVOKER AS $$
DECLARE
  actual text[];
BEGIN
  PERFORM pg_temp.sign_in(account);
  PERFORM pg_temp.expect((SELECT count(*) FROM public.sts_applications) = raw_count,
                         'full application scope for account ' || account);
  IF account NOT IN (1,2,3) THEN
    PERFORM pg_temp.expect(NOT EXISTS (SELECT FROM public.sts_applications
                           WHERE applicant_id <> pg_temp.fixture_id(account)), 'full forms are owner-only');
  END IF;
  SELECT ARRAY(SELECT application_no FROM public.sts_review_queue ORDER BY application_no) INTO actual;
  PERFORM pg_temp.expect(actual = ARRAY(SELECT unnest(expected_queue) ORDER BY 1),
                         'queue for account ' || account || ': ' || actual::text);
END;
$$;

SET LOCAL ROLE authenticated;
SELECT pg_temp.check_account(id, raw_count, queue) FROM (VALUES
  (1,16, ARRAY['T-STAFF','H-ASSIGNED','H-MATCH','H-OVERRIDE','G-READY','C-READY','F-CHAIR']),
  (2,16, ARRAY['T-STAFF','F-CHAIR']),
  (3,16, ARRAY['T-STAFF','T-PEER','F-PEER','F-CHAIR']),
  (4,5,  ARRAY[]::text[]), (5,3, ARRAY[]::text[]),
  (6,2,  ARRAY['H-ASSIGNED']), (7,0, ARRAY['H-MATCH','H-OVERRIDE']),
  (8,1,  ARRAY['G-READY']), (9,1, ARRAY['C-READY']),
  (10,1, ARRAY[]::text[]), (11,0, ARRAY[]::text[]), (12,0, ARRAY[]::text[]), (13,0, ARRAY[]::text[])
) cases(id,raw_count,queue);

SELECT pg_temp.sign_in(6);
SELECT pg_temp.expect((SELECT array_agg(application_no) FROM public.sts_review_history) = ARRAY['F-PEER'],
                      'assigned HOD sees their own historical decision');
SELECT pg_temp.expect((SELECT array_agg(form_type) FROM public.sts_application_drafts) = ARRAY['TEA'],
                      'HOD sees own TEA draft');
SELECT pg_temp.sign_in(7);
SELECT pg_temp.expect(NOT EXISTS (SELECT FROM public.sts_review_history), 'HOD reassignment hides old history');
SELECT pg_temp.sign_in(8);
SELECT pg_temp.expect((SELECT count(*) FROM public.sts_review_history WHERE stage = 'gm') = 2
                      AND (SELECT count(*) FROM public.sts_review_history) = 2, 'GM sees only own decisions');
SELECT pg_temp.sign_in(10);
SELECT pg_temp.expect((SELECT array_agg(application_no) FROM public.sts_review_history) = ARRAY['X-LEGACY'],
                      'Finance retains its own historical action');
SELECT pg_temp.expect(NOT EXISTS (SELECT FROM public.sts_application_drafts), 'legacy Finance has no form drafts');
SELECT pg_temp.sign_in(1);
SELECT pg_temp.expect((SELECT count(*) FROM public.sts_review_history) = 15
                      AND NOT EXISTS (SELECT FROM public.sts_application_drafts), 'Admin oversight and draft privacy');
SELECT pg_temp.sign_in(2);
SELECT pg_temp.expect((SELECT count(*) FROM public.sts_review_history) = 15
                      AND (SELECT count(*) FROM public.sts_application_drafts) = 1, 'Training oversight and own draft');
SELECT pg_temp.sign_in(4);
SELECT pg_temp.expect(NOT EXISTS (SELECT FROM public.sts_review_history)
                      AND (SELECT count(*) FROM public.sts_application_reviews) = 1, 'applicant reads own full history');
SELECT pg_temp.expect((SELECT array_agg(form_type) FROM public.sts_application_drafts) = ARRAY['BPL'],
                      'staff sees own permitted form drafts');
SELECT pg_temp.expect((SELECT count(*) FROM public.sts_notifications) = 1
                      AND (SELECT count(*) FROM public.sts_application_versions) = 1
                      AND (SELECT count(*) FROM public.sts_application_attachments) = 1, 'applicant reads own records');

DO $$
DECLARE
  relation_name text;
  account integer;
  visible boolean;
BEGIN
  FOREACH account IN ARRAY ARRAY[11,12] LOOP
    PERFORM pg_temp.sign_in(account);
    FOREACH relation_name IN ARRAY ARRAY[
      'sts_profiles','sts_departments','sts_applications','sts_application_reviews','sts_application_drafts',
      'sts_application_versions','sts_application_attachments','sts_calendar_events','sts_notifications',
      'sts_review_queue','sts_review_history'
    ] LOOP
      EXECUTE format('SELECT EXISTS (SELECT FROM public.%I)', relation_name) INTO visible;
      PERFORM pg_temp.expect(NOT visible, format('account %s cannot read %s', account, relation_name));
    END LOOP;
  END LOOP;
END;
$$;
RESET ROLE;
SELECT pg_temp.expect(NOT EXISTS (
  SELECT FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
  WHERE n.nspname = 'public' AND left(c.relname, 4) = 'sts_' AND c.relkind IN ('r','v')
    AND (has_table_privilege('anon', c.oid, 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE')
      OR has_table_privilege('authenticated', c.oid, 'INSERT,UPDATE,DELETE,TRUNCATE')
      OR (c.relkind = 'r' AND NOT c.relrowsecurity))
), 'all STS tables use RLS and the client surface is read-only');
SELECT pg_temp.expect(NOT EXISTS (
  SELECT FROM information_schema.columns
  WHERE table_schema = 'public' AND table_name IN ('sts_review_queue','sts_review_history')
    AND column_name IN ('payload','storage_path','review_note','applicant_id','reviewer_id')
), 'review projections exclude raw form and attachment data');
SELECT pg_temp.expect(NOT has_schema_privilege('anon', 'sts_private','USAGE')
  AND NOT has_function_privilege('anon','sts_private.review_items(boolean)','EXECUTE'),
  'anonymous access to reviewer helpers is closed');
ROLLBACK;
