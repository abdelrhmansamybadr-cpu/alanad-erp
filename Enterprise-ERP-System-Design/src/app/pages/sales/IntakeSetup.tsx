import { useState } from "react";
import { toast } from "sonner";
import { Trash2 } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, put } from "../../hooks/useApi";
import { apiRequest } from "../../services/api";
import { ErrorBox, Field, selectClass } from "../../components/inventory/common";
import { SalesNav } from "../../components/sales/SalesNav";

interface Profile { customer_id: number; customer_name: string; sender_emails: string | null; target_margin_pct: string | null; default_box_kg: string | null; contract_grade?: string | null; contract_ref: string | null; contract_notes: string | null; is_active: number }
interface Setup { profiles: Profile[]; unit_weights: { id: number; customer_name: string | null; item_name: string | null; unit: string; kg_per_unit: number }[]; aliases: { id: number; alias: string; customer_name: string | null; item_name: string }[];
  mailbox: { host: string; port: number; user: string; folder: string; password_set: boolean }; ai: { model: string; key_set: boolean; sdk_installed: boolean } }

/** who sends us orders and how to read them: per customer the sender addresses, margin, box weight and contract; unit weights; the mailbox; the AI reader */
export function IntakeSetup() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const s = useApi<Setup>("/intake-setup");
  const customers = useApi<{ id: number; name: string }[]>("/customers");
  const items = useApi<{ id: number; name: string }[]>("/items");
  const [p, setP] = useState<Record<string, string>>({});
  const [w, setW] = useState<Record<string, string>>({ unit: "box" });
  const [mb, setMb] = useState<Record<string, string> | null>(null);
  const [ai, setAi] = useState("");
  const [error, setError] = useState("");
  const admin = can("admin", "manage");
  const edit = can("intake-setup", "edit");
  const go = async (fn: () => Promise<unknown>, ok: string, done?: () => void) => { setError(""); try { await fn(); toast.success(ok); done?.(); s.reload(); } catch (e: any) { setError(e.message); } };
  const pick = (id: string) => { const x = s.data?.profiles.find((q) => String(q.customer_id) === id); setP({ customer_id: id, sender_emails: x?.sender_emails ?? "", target_margin_pct: x?.target_margin_pct ?? "", default_box_kg: x?.default_box_kg ?? "", contract_grade: x?.contract_grade ?? "", contract_ref: x?.contract_ref ?? "", contract_notes: x?.contract_notes ?? "" }); };

  return (
    <div className="space-y-6">
      <SalesNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Order set-up", "إعداد الطلبيات")}</h1>
        <p className="text-muted-foreground mt-1">{T("The companies that send us orders: their e-mail addresses (so an e-mail is matched to them), the margin we need, how much a box or a bag weighs, and the contract.", "الشركات التي ترسل لنا طلبيات: عناوين بريدها (لتُعرف الطلبية تلقائياً)، ونسبة الربح المطلوبة، ووزن الصندوق والكيس، والعقد.")}</p>
      </div>
      <ErrorBox message={s.error || error} />

      <Card className="p-6 space-y-3">
        <h2 className="text-lg font-semibold">{T("Customers", "العملاء")}</h2>
        {edit && <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
          <Field id="pf_c" label={T("Customer", "العميل")}><select id="pf_c" className={selectClass} value={p.customer_id ?? ""} onChange={(e) => pick(e.target.value)}><option value="">…</option>{customers.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
          <Field id="pf_m" label={T("Target margin %", "نسبة الربح المستهدفة %")}><Input id="pf_m" type="number" step="0.1" dir="ltr" value={p.target_margin_pct ?? ""} onChange={(e) => setP({ ...p, target_margin_pct: e.target.value })} /></Field>
          <Field id="pf_b" label={T("One box weighs (kg)", "وزن الصندوق (كجم)")}><Input id="pf_b" type="number" step="0.1" dir="ltr" value={p.default_box_kg ?? ""} onChange={(e) => setP({ ...p, default_box_kg: e.target.value })} /></Field>
          <Field id="pf_e" label={T("Their order e-mails (one per line; @domain for all of them)", "بريد الطلبيات لديهم (سطر لكل عنوان؛ ‎@النطاق لكل عناوينهم)")} className="md:col-span-2"><textarea id="pf_e" dir="ltr" className="w-full border rounded-md p-2 text-sm min-h-[70px] bg-background" value={p.sender_emails ?? ""} onChange={(e) => setP({ ...p, sender_emails: e.target.value })} /></Field>
          <Field id="pf_g" label={T("Grade it buys (contract)", "الدرجة التي يشتريها (العقد)")}><select id="pf_g" className={selectClass} value={p.contract_grade ?? ""} onChange={(e) => setP({ ...p, contract_grade: e.target.value })}><option value="">—</option><option value="A">{T("High", "عالية")}</option><option value="B">{T("Second", "درجة ثانية")}</option><option value="C">{T("Low", "منخفضة")}</option></select></Field>
          <Field id="pf_ct" label={T("Contract reference", "مرجع العقد")}><Input id="pf_ct" value={p.contract_ref ?? ""} onChange={(e) => setP({ ...p, contract_ref: e.target.value })} /></Field>
          <Field id="pf_n" label={T("Contract terms to remember", "شروط العقد للتذكير")} className="md:col-span-3"><Input id="pf_n" value={p.contract_notes ?? ""} onChange={(e) => setP({ ...p, contract_notes: e.target.value })} /></Field>
          <Button className="md:col-span-3 justify-self-start" disabled={!p.customer_id} onClick={() => go(() => put("/intake-setup/profile", { ...p, customer_id: Number(p.customer_id) }), T("Saved", "تم الحفظ"))}>{T("Save customer", "حفظ العميل")}</Button>
        </div>}
        <Table>
          <TableHeader><TableRow><TableHead>{T("Customer", "العميل")}</TableHead><TableHead>{T("E-mails", "البريد")}</TableHead><TableHead>{T("Margin", "الربح")}</TableHead><TableHead>{T("Box", "الصندوق")}</TableHead><TableHead>{T("Contract", "العقد")}</TableHead></TableRow></TableHeader>
          <TableBody>{s.data?.profiles.map((x) => (
            <TableRow key={x.customer_id} className="cursor-pointer" onClick={() => edit && pick(String(x.customer_id))}>
              <TableCell>{x.customer_name}</TableCell><TableCell dir="ltr" className="text-xs whitespace-pre-line">{x.sender_emails}</TableCell><TableCell>{x.target_margin_pct ?? T("default", "الافتراضي")}%</TableCell>
              <TableCell dir="ltr">{x.default_box_kg ?? "10"} kg</TableCell><TableCell className="text-sm">{x.contract_ref}</TableCell>
            </TableRow>))}</TableBody>
        </Table>
      </Card>

      <Card className="p-6 space-y-3">
        <h2 className="text-lg font-semibold">{T("How much one unit weighs", "وزن الوحدة")}</h2>
        <p className="text-sm text-muted-foreground">{T("The most specific rule wins: this customer and item, then this customer, then this item, then everyone.", "الأدق يغلب: هذا العميل وهذا الصنف، ثم هذا العميل، ثم هذا الصنف، ثم الجميع.")}</p>
        {edit && <div className="grid grid-cols-2 md:grid-cols-5 gap-3 items-end">
          <Field id="uw_c" label={T("Customer", "العميل")}><select id="uw_c" className={selectClass} value={w.customer_id ?? ""} onChange={(e) => setW({ ...w, customer_id: e.target.value })}><option value="">{T("everyone", "الجميع")}</option>{customers.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
          <Field id="uw_i" label={T("Item", "الصنف")}><select id="uw_i" className={selectClass} value={w.item_id ?? ""} onChange={(e) => setW({ ...w, item_id: e.target.value })}><option value="">{T("every item", "كل الأصناف")}</option>{items.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></Field>
          <Field id="uw_u" label={T("Unit", "الوحدة")}><select id="uw_u" className={selectClass} value={w.unit} onChange={(e) => setW({ ...w, unit: e.target.value })}>{[["box", "صندوق"], ["carton", "كرتون"], ["bag", "كيس"], ["piece", "حبة"], ["bunch", "ربطة"], ["tray", "طبق"], ["pack", "عبوة"]].map(([v, ar]) => <option key={v} value={v}>{T(v, ar)}</option>)}</select></Field>
          <Field id="uw_k" label={T("kg in one", "كجم للوحدة")}><Input id="uw_k" type="number" step="0.001" dir="ltr" value={w.kg ?? ""} onChange={(e) => setW({ ...w, kg: e.target.value })} /></Field>
          <Button disabled={!w.kg} onClick={() => go(() => put("/intake-setup/weight", { customer_id: w.customer_id ? Number(w.customer_id) : null, item_id: w.item_id ? Number(w.item_id) : null, unit: w.unit, kg_per_unit: Number(w.kg) }), T("Saved", "تم الحفظ"), () => setW({ unit: w.unit }))}>{T("Save", "حفظ")}</Button>
        </div>}
        <div className="flex flex-wrap gap-2">{s.data?.unit_weights.map((x) => (
          <Badge key={x.id} variant="outline" className="gap-2 py-1">{x.unit} = {x.kg_per_unit} kg · {x.customer_name ?? T("everyone", "الجميع")} · {x.item_name ?? T("every item", "كل الأصناف")}
            {edit && x.unit !== "kg" && <button aria-label="delete" onClick={() => go(() => apiRequest(`/intake-setup/weight/${x.id}`, { method: "DELETE" }), T("Removed", "حُذف"))}><Trash2 className="h-3 w-3" /></button>}</Badge>))}</div>
      </Card>

      {s.data && s.data.aliases.length > 0 && (
        <Card className="p-6 space-y-2">
          <h2 className="text-lg font-semibold">{T("Names learned from the reviews", "أسماء تعلّمها النظام من المراجعة")}</h2>
          <div className="flex flex-wrap gap-2">{s.data.aliases.map((a) => <Badge key={a.id} variant="outline" className="gap-2 py-1">"{a.alias}" → {a.item_name}{a.customer_name ? ` · ${a.customer_name}` : ""}
            {edit && <button aria-label="delete" onClick={() => go(() => apiRequest(`/intake-setup/alias/${a.id}`, { method: "DELETE" }), T("Removed", "حُذف"))}><Trash2 className="h-3 w-3" /></button>}</Badge>)}</div>
        </Card>
      )}

      {admin && s.data && (
        <div className="grid md:grid-cols-2 gap-6">
          <Card className="p-6 space-y-3">
            <h2 className="text-lg font-semibold">{T("Orders mailbox", "صندوق بريد الطلبيات")} {s.data.mailbox.password_set ? <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("set", "مضبوط")}</Badge> : <Badge variant="outline">{T("not set", "غير مضبوط")}</Badge>}</h2>
            {(() => { const m = mb ?? { host: s.data.mailbox.host, port: String(s.data.mailbox.port), user: s.data.mailbox.user, folder: s.data.mailbox.folder, password: "" }; return (<>
              <Field id="mb_h" label={T("IMAP server", "خادم IMAP")}><Input id="mb_h" dir="ltr" placeholder="imap.hostinger.com" value={m.host} onChange={(e) => setMb({ ...m, host: e.target.value })} /></Field>
              <div className="grid grid-cols-2 gap-2"><Field id="mb_p" label={T("Port", "المنفذ")}><Input id="mb_p" dir="ltr" value={m.port} onChange={(e) => setMb({ ...m, port: e.target.value })} /></Field><Field id="mb_f" label={T("Folder", "المجلد")}><Input id="mb_f" dir="ltr" value={m.folder} onChange={(e) => setMb({ ...m, folder: e.target.value })} /></Field></div>
              <Field id="mb_u" label={T("E-mail address", "البريد")}><Input id="mb_u" dir="ltr" value={m.user} onChange={(e) => setMb({ ...m, user: e.target.value })} /></Field>
              <Field id="mb_pw" label={s.data.mailbox.password_set ? T("Password (leave empty to keep)", "كلمة المرور (اتركها فارغة للإبقاء)") : T("Password", "كلمة المرور")}><Input id="mb_pw" type="password" autoComplete="new-password" value={m.password} onChange={(e) => setMb({ ...m, password: e.target.value })} /></Field>
              <Button onClick={() => go(() => put("/intake-setup/mailbox", { host: m.host, port: Number(m.port), user: m.user, folder: m.folder, password: m.password || undefined }), T("Saved", "تم الحفظ"), () => setMb(null))}>{T("Save", "حفظ")}</Button>
              <p className="text-xs text-muted-foreground">{T("The password is stored encrypted and never shown again.", "تُحفظ كلمة المرور مشفّرة ولا تُعرض مرة أخرى.")}</p>
            </>); })()}
          </Card>
          <Card className="p-6 space-y-3">
            <h2 className="text-lg font-semibold">{T("AI reader for the PDFs", "قارئ الذكاء الاصطناعي للملفات")} {s.data.ai.key_set && s.data.ai.sdk_installed ? <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("ready", "جاهز")}</Badge> : <Badge variant="outline">{T("not ready", "غير جاهز")}</Badge>}</h2>
            <p className="text-sm text-muted-foreground">{T("With it, any order layout (Arabic or English) is read line by line; without it, only PDFs that carry text are guessed and you type the rest.", "بوجوده تُقرأ أي طلبية (عربي أو إنجليزي) بنداً بنداً؛ وبدونه تُخمَّن فقط الملفات التي تحتوي نصاً ويُدخل الباقي يدوياً.")}</p>
            <p className="text-sm">{T("Key", "المفتاح")}: {s.data.ai.key_set ? T("set", "مضبوط") : T("not set", "غير مضبوط")} · {T("Library on the server", "المكتبة على الخادم")}: {s.data.ai.sdk_installed ? T("installed", "مثبتة") : T("not installed", "غير مثبتة")} · {T("Model", "النموذج")}: <span dir="ltr">{s.data.ai.model}</span></p>
            <Field id="ai_k" label={T("Anthropic API key", "مفتاح Anthropic API")}><Input id="ai_k" type="password" autoComplete="off" dir="ltr" placeholder="sk-ant-…" value={ai} onChange={(e) => setAi(e.target.value)} /></Field>
            <Button disabled={!ai} onClick={() => go(() => put("/intake-setup/ai", { api_key: ai }), T("Saved", "تم الحفظ"), () => setAi(""))}>{T("Save key", "حفظ المفتاح")}</Button>
          </Card>
        </div>
      )}
    </div>
  );
}
