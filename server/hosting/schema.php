<?php
// WorkBoard AMS — daftar tabel & kolom (sama persis dengan Supabase lama).
// Dipakai oleh api.php (cek kolom, nilai bawaan, bentuk data), setup (buat tabel MySQL) dan import.
// Format kolom: [tipe, wajib_isi, nilai_bawaan]
//   tipe: uuid text date time ts bool int float num json textarr
//   nilai bawaan: null | 'gen' (uuid baru) | 'now' | 'today' (tanggal UTC, seperti CURRENT_DATE Supabase) | 'me' (nama user login) | ['v' => nilai]
return [
  'app_links' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'label' => ['text', true, null], 'url' => ['text', true, null], 'kategori' => ['text', false, ['v' => 'Lainnya']],
    'deskripsi' => ['text', false, null], 'emoji' => ['text', false, ['v' => '🔗']], 'urutan' => ['int', false, ['v' => 0]], 'created_at' => ['ts', false, 'now']]],
  'attendance' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'user_name' => ['text', true, null], 'tanggal' => ['date', true, null], 'clock_in' => ['ts', false, null], 'clock_out' => ['ts', false, null],
    'status' => ['text', true, ['v' => 'hadir']], 'terlambat_menit' => ['int', false, ['v' => 0]], 'lat_in' => ['float', false, null], 'lng_in' => ['float', false, null],
    'lat_out' => ['float', false, null], 'lng_out' => ['float', false, null], 'foto_in' => ['text', false, null], 'foto_out' => ['text', false, null],
    'keterangan' => ['text', false, null], 'created_at' => ['ts', false, 'now']]],
  'attendance_backup_before_20261029' => ['pk' => null, 'internal' => true, 'cols' => [
    'id' => ['uuid', false, null], 'user_name' => ['text', false, null], 'tanggal' => ['date', false, null], 'clock_in' => ['ts', false, null], 'clock_out' => ['ts', false, null],
    'status' => ['text', false, null], 'terlambat_menit' => ['int', false, null], 'lat_in' => ['float', false, null], 'lng_in' => ['float', false, null],
    'lat_out' => ['float', false, null], 'lng_out' => ['float', false, null], 'foto_in' => ['text', false, null], 'foto_out' => ['text', false, null],
    'keterangan' => ['text', false, null], 'created_at' => ['ts', false, null]]],
  'chat_channels' => ['pk' => 'id', 'check' => ['type' => ['umum', 'bagian', 'dm']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'type' => ['text', true, null], 'name' => ['text', true, null], 'participants' => ['json', false, null], 'created_by' => ['text', false, null],
    'created_at' => ['ts', false, 'now'], 'hidden_by' => ['json', false, ['v' => []]]]],
  'chat_messages' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'channel_id' => ['uuid', false, null], 'sender' => ['text', true, null], 'body' => ['text', false, null], 'attachments' => ['json', false, ['v' => []]],
    'created_at' => ['ts', false, 'now'], 'is_edited' => ['bool', false, ['v' => false]], 'reply_to' => ['uuid', false, null], 'reply_snapshot' => ['json', false, null]]],
  'leave_requests' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'user_name' => ['text', true, null], 'tipe' => ['text', true, null], 'dari_tanggal' => ['date', true, null], 'sampai_tanggal' => ['date', true, null],
    'alasan' => ['text', false, null], 'status' => ['text', false, ['v' => 'approved']], 'created_at' => ['ts', false, 'now'], 'catatan_admin' => ['text', false, null]]],
  'logbook_entries' => ['pk' => 'id', 'check' => ['type' => ['meeting', 'report', 'note', 'issue']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'entry_date' => ['date', true, 'today'], 'type' => ['text', false, ['v' => 'note']], 'title' => ['text', true, null], 'body' => ['text', false, null],
    'tags' => ['textarr', false, ['v' => []]], 'created_by' => ['text', false, null], 'created_at' => ['ts', false, 'now'], 'updated_at' => ['ts', false, 'now'],
    'is_private' => ['bool', true, ['v' => false]], 'attachments' => ['json', false, ['v' => []]], 'tracker_item_id' => ['uuid', false, null]], 'touch' => true],
  'mom_meetings' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'meeting_date' => ['date', true, null], 'title' => ['text', true, ['v' => '']], 'meeting_type' => ['text', true, ['v' => 'OFFLINE MEETING']],
    'leader' => ['text', false, ['v' => '']], 'attendees' => ['text', false, ['v' => '']],
    'observers' => ['text', false, ['v' => 'Mohon dikoreksi apabila dalam MOM ini terdapat kesalahan / ada yang perlu ditambahkan']],
    'minutes_by' => ['text', false, ['v' => '']], 'topics' => ['json', true, ['v' => []]], 'created_by' => ['text', false, 'me'],
    'created_at' => ['ts', true, 'now'], 'updated_at' => ['ts', true, 'now']]],
  'notepad_items' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'title' => ['text', true, null], 'body' => ['text', false, null], 'is_pinned' => ['bool', false, ['v' => false]],
    'is_private' => ['bool', false, ['v' => false]], 'created_by' => ['text', false, null], 'created_at' => ['ts', false, 'now']]],
  'notes' => ['pk' => 'id', 'check' => ['category' => ['finance', 'ops', 'hr', 'strat', 'general']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'title' => ['text', true, null], 'category' => ['text', false, ['v' => 'ops']], 'body' => ['text', false, null], 'is_pinned' => ['bool', false, ['v' => false]],
    'created_by' => ['text', false, null], 'created_at' => ['ts', false, 'now'], 'updated_at' => ['ts', false, 'now'], 'is_private' => ['bool', true, ['v' => false]]], 'touch' => true],
  'online_presence' => ['pk' => 'user_name', 'cols' => [
    'user_name' => ['text', true, null], 'last_seen' => ['ts', false, 'now']]],
  'password_vault' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'label' => ['text', true, null], 'tipe' => ['text', false, ['v' => 'Password']], 'akun' => ['text', false, null], 'nilai' => ['text', true, null],
    'kategori' => ['text', false, ['v' => 'Lainnya']], 'catatan' => ['text', false, null], 'is_private' => ['bool', false, ['v' => true]], 'created_by' => ['text', false, null],
    'created_at' => ['ts', false, 'now']]],
  'password_vault_v2' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'data_encrypted' => ['text', true, null], 'iv' => ['text', true, null], 'created_by' => ['text', true, null],
    'created_at' => ['ts', false, 'now'], 'updated_at' => ['ts', false, 'now']]],
  'project_portfolio' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'entry_date' => ['date', true, 'today'], 'entry_type' => ['text', true, ['v' => 'project']], 'title' => ['text', true, null],
    'customer_name' => ['text', false, null], 'source_type' => ['text', false, null], 'source_detail' => ['text', false, null], 'partner_vendor' => ['text', false, null],
    'reference_no' => ['text', false, null], 'decision' => ['text', true, ['v' => 'review']], 'stage' => ['text', true, ['v' => 'incoming']], 'notes' => ['text', false, null],
    'estimated_value' => ['num', false, null], 'attachments' => ['json', false, ['v' => []]], 'is_private' => ['bool', false, ['v' => false]], 'created_by' => ['text', false, null],
    'created_at' => ['ts', false, 'now'], 'updated_at' => ['ts', false, 'now'], 'customer_pic' => ['text', false, null], 'customer_contact' => ['text', false, null],
    'outcome' => ['text', true, ['v' => 'pending']], 'outcome_reason' => ['text', false, null], 'next_action' => ['text', false, null], 'next_action_date' => ['date', false, null],
    'ams_quote_value' => ['num', false, null], 'vendor_value' => ['num', false, null], 'final_order_value' => ['num', false, null]]],
  'push_config' => ['pk' => 'id', 'internal' => true, 'cols' => [
    'id' => ['int', true, ['v' => 1]], 'public_key' => ['text', true, null], 'private_key' => ['text', true, null], 'created_at' => ['ts', false, 'now']]],
  'push_subscriptions' => ['pk' => 'id', 'unique' => [['endpoint']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'user_name' => ['text', true, null], 'endpoint' => ['text', true, null], 'p256dh' => ['text', true, null], 'auth' => ['text', true, null],
    'user_agent' => ['text', false, null], 'created_at' => ['ts', true, 'now'], 'updated_at' => ['ts', true, 'now']]],
  'recurring_templates' => ['pk' => 'id', 'cols' => [
    'id' => ['uuid', true, 'gen'], 'target_table' => ['text', true, null], 'frequency' => ['text', true, null], 'start_date' => ['date', true, null], 'next_run' => ['date', true, null],
    'is_active' => ['bool', false, ['v' => true]], 'is_private' => ['bool', false, ['v' => false]], 'template_data' => ['json', true, null], 'created_by' => ['text', false, null],
    'created_at' => ['ts', false, 'now']]],
  'schedule_events' => ['pk' => 'id', 'unique' => [['recurring_template_id', 'occurrence_date']], 'check' => ['category' => ['blue', 'amber', 'green', 'purple', 'red']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'event_date' => ['date', true, 'today'], 'time_start' => ['time', true, null], 'title' => ['text', true, null], 'location' => ['text', false, null],
    'category' => ['text', false, ['v' => 'blue']], 'created_by' => ['text', false, null], 'created_at' => ['ts', false, 'now'], 'updated_at' => ['ts', false, 'now'],
    'is_private' => ['bool', true, ['v' => false]], 'recurring_template_id' => ['uuid', false, null], 'occurrence_date' => ['date', false, null], 'carried_from' => ['date', false, null]], 'touch' => true],
  'subscribers' => ['pk' => 'id', 'internal' => true, 'unique' => [['email']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'email' => ['text', true, null], 'first_name' => ['text', false, null], 'last_name' => ['text', false, null],
    'is_active' => ['bool', true, ['v' => true]], 'created_at' => ['ts', false, 'now']]],
  'time_plan_tracker' => ['pk' => 'id', 'unique' => [['recurring_template_id', 'occurrence_date']], 'check' => ['status' => ['in_progress', 'done', 'not_started', 'skipped', 'on_hold', 'overdue']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'subject' => ['text', true, null], 'assignment' => ['text', false, null], 'status' => ['text', true, ['v' => 'in_progress']],
    'schedule_duration' => ['text', false, null], 'start_date' => ['date', false, null], 'due_date' => ['date', false, null], 'notes' => ['text', false, null],
    'is_private' => ['bool', false, ['v' => false]], 'created_by' => ['text', false, null], 'created_at' => ['ts', false, 'now'], 'updated_at' => ['ts', false, 'now'],
    'recurring_template_id' => ['uuid', false, null], 'occurrence_date' => ['date', false, null], 'is_urgent' => ['bool', false, ['v' => false]],
    'is_important' => ['bool', false, ['v' => false]], 'priority' => ['text', false, ['v' => 'medium']], 'category' => ['text', false, ['v' => 'Lainnya']]]],
  'todos' => ['pk' => 'id', 'check' => ['priority' => ['high', 'med', 'low']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'text' => ['text', true, null], 'priority' => ['text', false, ['v' => 'med']], 'due_date' => ['date', false, null], 'is_done' => ['bool', false, ['v' => false]],
    'done_at' => ['ts', false, null], 'assigned_to' => ['text', false, null], 'created_by' => ['text', false, null], 'created_at' => ['ts', false, 'now'], 'updated_at' => ['ts', false, 'now'],
    'is_private' => ['bool', true, ['v' => false]], 'is_urgent' => ['bool', false, ['v' => false]], 'is_important' => ['bool', false, ['v' => false]]], 'touch' => true],
  'tracker_items' => ['pk' => 'id', 'check' => ['status' => ['wait', 'prog', 'done', 'late', 'not_started', 'skipped', 'on_hold', 'overdue']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'item_date' => ['date', true, 'today'], 'name' => ['text', true, null], 'plan_time' => ['text', false, null], 'actual_time' => ['text', false, null],
    'status' => ['text', false, ['v' => 'wait']], 'progress_pct' => ['int', false, ['v' => 0]], 'created_by' => ['text', false, null], 'created_at' => ['ts', false, 'now'],
    'updated_at' => ['ts', false, 'now'], 'is_private' => ['bool', true, ['v' => false]], 'assignment' => ['text', false, null], 'start_date' => ['date', false, null],
    'due_date' => ['date', false, null]], 'touch' => true],
  'vault_keys' => ['pk' => 'id', 'unique' => [['user_name']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'user_name' => ['text', true, null], 'salt_master' => ['text', true, null], 'salt_recovery' => ['text', true, null],
    'dek_wrapped_master' => ['text', true, null], 'iv_wrapped_master' => ['text', true, null], 'dek_wrapped_recovery' => ['text', true, null],
    'iv_wrapped_recovery' => ['text', true, null], 'recovery_shown' => ['bool', false, ['v' => false]], 'created_at' => ['ts', false, 'now']]],
  'workboard_holidays' => ['pk' => 'holiday_date', 'check' => ['kind' => ['national', 'cuti']], 'cols' => [
    'holiday_date' => ['date', true, null], 'name' => ['text', true, null], 'kind' => ['text', true, ['v' => 'national']], 'is_off' => ['bool', true, ['v' => true]]]],
  'workboard_kpi_daily_entries' => ['pk' => 'id', 'check' => ['role_key' => ['b2b', 'admin'], 'status' => ['done', 'in_progress', 'blocked']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'user_id' => ['uuid', true, null], 'entry_date' => ['date', true, null], 'role_key' => ['text', true, null], 'category' => ['text', true, null],
    'activity' => ['text', true, null], 'target_value' => ['num', false, null], 'actual_value' => ['num', false, null], 'status' => ['text', true, ['v' => 'in_progress']],
    'notes' => ['text', false, null], 'created_at' => ['ts', true, 'now']]],
  'workboard_kpi_entries' => ['pk' => 'id', 'unique' => [['user_id', 'period', 'role_key']], 'check' => ['role_key' => ['b2b', 'admin']], 'cols' => [
    'id' => ['uuid', true, 'gen'], 'user_id' => ['uuid', true, null], 'period' => ['text', true, null], 'role_key' => ['text', true, null], 'values' => ['json', true, ['v' => new stdClass()]],
    'updated_at' => ['ts', true, 'now']]],
  'workboard_profiles' => ['pk' => 'id', 'check' => ['role' => ['owner', 'management', 'staff']], 'cols' => [
    'id' => ['uuid', true, null], 'full_name' => ['text', true, null], 'email' => ['text', false, null], 'role' => ['text', true, ['v' => 'staff']], 'is_active' => ['bool', true, ['v' => true]],
    'onboarding_complete' => ['bool', true, ['v' => false]], 'created_at' => ['ts', true, 'now'], 'updated_at' => ['ts', true, 'now']]],
];
