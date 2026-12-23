-- Sekali pakai (dihapus lagi setelah pindahan): ekspor SEMUA data WorkBoard untuk server AMS.
-- Hanya jalan kalau kunci rahasia cocok (yang disimpan di sini cuma sidik jarinya / sha256).
create or replace function public.workboard_export_all(p_secret text)
returns json language plpgsql security definer set search_path = public, extensions, pg_temp as $$
declare r json; t text; tables json := '{}'::json;
begin
  if encode(extensions.digest(coalesce(p_secret,''), 'sha256'), 'hex') <> '__HASH__' then raise exception 'forbidden'; end if;
  select json_object_agg(table_name, (select coalesce(json_agg(x), '[]'::json) from (select * from public.workboard_export_rows(table_name)) x)) into tables
    from information_schema.tables where table_schema='public' and table_type='BASE TABLE';
  select json_build_object(
    'tables', tables,
    'auth_users', (select coalesce(json_agg(json_build_object('id',u.id,'email',u.email,'encrypted_password',u.encrypted_password,'email_confirmed_at',u.email_confirmed_at,
        'raw_user_meta_data',u.raw_user_meta_data,'last_sign_in_at',u.last_sign_in_at,'created_at',u.created_at,'updated_at',u.updated_at,
        'providers',(select coalesce(json_agg(i.provider order by i.created_at),'[]'::json) from auth.identities i where i.user_id=u.id),
        'google_sub',(select i.provider_id from auth.identities i where i.user_id=u.id and i.provider='google' limit 1))),'[]'::json) from auth.users u),
    'storage', (select coalesce(json_agg(json_build_object('bucket',o.bucket_id,'name',o.name,'size',(o.metadata->>'size')::bigint,'mime',o.metadata->>'mimetype','owner',o.owner,'created_at',o.created_at)),'[]'::json) from storage.objects o)
  ) into r;
  return r;
end $$;
create or replace function public.workboard_export_rows(p_table text) returns setof json language plpgsql security definer set search_path = public, pg_temp as $$
begin return query execute format('select row_to_json(t) from public.%I t', p_table); end $$;
revoke all on function public.workboard_export_rows(text) from public, anon, authenticated;
grant execute on function public.workboard_export_all(text) to anon;
