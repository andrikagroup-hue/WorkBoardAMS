-- Sekali pakai (dihapus lagi setelah pindahan): ekspor SEMUA data WorkBoard untuk server AMS, per bagian.
-- Hanya jalan kalau kunci rahasia cocok (yang disimpan di sini cuma sidik jarinya / sha256).
drop function if exists public.workboard_export_all(text);
create or replace function public.workboard_export_all(p_secret text, p_part text default 'meta', p_offset int default 0, p_limit int default 100000)
returns json language plpgsql security definer set search_path = public, extensions, pg_temp as $$
declare r json;
begin
  if encode(extensions.digest(coalesce(p_secret,''), 'sha256'), 'hex') <> '__HASH__' then raise exception 'forbidden'; end if;
  if p_part = 'meta' then
    select json_build_object(
      'counts', (select json_object_agg(table_name, (xpath('/row/c/text()', query_to_xml(format('select count(*) as c from public.%I', table_name), false, true, '')))[1]::text::int)
                 from information_schema.tables where table_schema='public' and table_type='BASE TABLE'),
      'auth_users', (select coalesce(json_agg(json_build_object('id',u.id,'email',u.email,'encrypted_password',u.encrypted_password,'email_confirmed_at',u.email_confirmed_at,
          'raw_user_meta_data',u.raw_user_meta_data,'last_sign_in_at',u.last_sign_in_at,'created_at',u.created_at,'updated_at',u.updated_at,
          'providers',(select coalesce(json_agg(i.provider order by i.created_at),'[]'::json) from auth.identities i where i.user_id=u.id),
          'google_sub',(select i.provider_id from auth.identities i where i.user_id=u.id and i.provider='google' limit 1))),'[]'::json) from auth.users u),
      'storage', (select coalesce(json_agg(json_build_object('bucket',o.bucket_id,'name',o.name,'size',(o.metadata->>'size')::bigint,'mime',o.metadata->>'mimetype','owner',o.owner,'created_at',o.created_at)),'[]'::json) from storage.objects o)
    ) into r;
    return r;
  end if;
  if not exists (select 1 from information_schema.tables where table_schema='public' and table_type='BASE TABLE' and table_name=p_part) then raise exception 'unknown table'; end if;
  execute format('select coalesce(json_agg(row_to_json(t) order by t.ctid), ''[]''::json) from public.%I t where t.ctid = any(array(select ctid from public.%I order by ctid offset %s limit %s))', p_part, p_part, greatest(p_offset,0), greatest(p_limit,1)) into r;
  return r;
end $$;
drop function if exists public.workboard_export_rows(text);
grant execute on function public.workboard_export_all(text, text, int, int) to anon;
