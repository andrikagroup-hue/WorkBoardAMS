// Supabase Edge Function: push-notify  (deploy with "Verify JWT" on; callers send the anon key)
//   GET  ?action=key        -> { publicKey }   (VAPID keys are generated once and kept in public.push_config)
//   POST { type, id }       -> sends Web Push for a To Do assignment ("todo") or a Work Talk message ("chat")
// The record is always re-read from the database, so callers cannot inject fake content.
import webpush from "npm:web-push@3.6.7";
import { createClient } from "npm:@supabase/supabase-js@2";

const sb = createClient(Deno.env.get("SUPABASE_URL")!, Deno.env.get("SUPABASE_SERVICE_ROLE_KEY")!);
const cors = { "Access-Control-Allow-Origin": "*", "Access-Control-Allow-Headers": "authorization, apikey, content-type", "Access-Control-Allow-Methods": "GET, POST, OPTIONS" };
const json = (o: unknown, status = 200) => new Response(JSON.stringify(o), { status, headers: { ...cors, "Content-Type": "application/json" } });
const norm = (s: unknown) => String(s ?? "").trim().toLowerCase();
const clip = (s: string, n = 140) => (s.length > n ? s.slice(0, n - 1) + "…" : s);
const stripMarkers = (s: string) => String(s || "").replace(/^(\[[^\]]{1,30}\]\s*)+/, "").trim();

let keysCache: { public_key: string; private_key: string } | null = null;
async function getKeys() {
  if (keysCache) return keysCache;
  const { data } = await sb.from("push_config").select("public_key,private_key").eq("id", 1).maybeSingle();
  if (data) { keysCache = data; return data; }
  const k = webpush.generateVAPIDKeys();
  await sb.from("push_config").upsert({ id: 1, public_key: k.publicKey, private_key: k.privateKey }, { onConflict: "id", ignoreDuplicates: true });
  const { data: again } = await sb.from("push_config").select("public_key,private_key").eq("id", 1).single();
  keysCache = again;
  return again!;
}

Deno.serve(async (req) => {
  if (req.method === "OPTIONS") return new Response("ok", { headers: cors });
  const keys = await getKeys();
  if (req.method === "GET") return json({ publicKey: keys.public_key });

  let payload: any;
  try { payload = await req.json(); } catch { return json({ error: "bad json" }, 400); }
  const { type, id } = payload || {};
  if (!id) return json({ skipped: "no id" });

  let recipients: string[] = [];
  let title = "WorkBoard", body = "", url = "/", tag = "wb";

  if (type === "todo") {
    const { data: t } = await sb.from("todos").select("*").eq("id", id).maybeSingle();
    if (!t || !t.assigned_to || t.is_done || norm(t.assigned_to) === norm(t.created_by)) return json({ skipped: "todo" });
    recipients = [t.assigned_to];
    title = `📋 New task from ${t.created_by || "WorkBoard"}`;
    body = clip(stripMarkers(t.text || t.title || ""));
    url = "/?panel=todo";
    tag = "todo-" + t.id;
  } else if (type === "chat") {
    const { data: m } = await sb.from("chat_messages").select("*").eq("id", id).maybeSingle();
    if (!m) return json({ skipped: "no message" });
    const { data: ch } = await sb.from("chat_channels").select("type,name,participants").eq("id", m.channel_id).maybeSingle();
    if (ch?.type === "dm") {
      recipients = Array.isArray(ch.participants) ? ch.participants : [];
    } else {
      const { data: ps } = await sb.from("workboard_profiles").select("full_name").eq("is_active", true);
      recipients = (ps || []).map((p: any) => p.full_name).filter(Boolean);
    }
    recipients = recipients.filter((n) => norm(n) !== norm(m.sender));
    title = ch?.type === "dm" ? `💬 ${m.sender}` : `💬 ${m.sender} · ${ch?.name || "Work Talk"}`;
    const hasFiles = Array.isArray(m.attachments) && m.attachments.length > 0;
    body = clip(String(m.body || "").trim() || (hasFiles ? "📎 Sent an attachment" : "New message"));
    url = `/?panel=chat&channel=${m.channel_id}`;
    tag = "chat-" + m.channel_id;
  } else {
    return json({ skipped: "unknown type" });
  }

  if (!recipients.length) return json({ sent: 0, reason: "no recipients" });
  const want = new Set(recipients.map(norm));
  const { data: subs, error } = await sb.from("push_subscriptions").select("id,user_name,endpoint,p256dh,auth");
  if (error) return json({ error: error.message }, 500);
  const targets = (subs || []).filter((s: any) => want.has(norm(s.user_name)));

  webpush.setVapidDetails("mailto:andrikagroup@gmail.com", keys.public_key, keys.private_key);
  const message = JSON.stringify({ title, body, url, tag });
  let sent = 0;
  const dead: string[] = [];
  await Promise.all(targets.map(async (s: any) => {
    try {
      await webpush.sendNotification({ endpoint: s.endpoint, keys: { p256dh: s.p256dh, auth: s.auth } }, message, { TTL: 86400, urgency: "high" });
      sent++;
    } catch (e: any) {
      if (e?.statusCode === 404 || e?.statusCode === 410) dead.push(s.id);
      else console.error("push failed", s.user_name, e?.statusCode, e?.body || e?.message);
    }
  }));
  if (dead.length) await sb.from("push_subscriptions").delete().in("id", dead);
  return json({ sent, targets: targets.length, removed: dead.length });
});
