import { useState } from "react";
import { toast } from "sonner";
import { Plus } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post, put } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { FinanceNav, GlAccount, num, today } from "../../components/finance/common";

interface Rec { id: number; name: string; description: string; frequency: string; next_date: string; end_date: string | null; is_active: boolean; amount: number; posted: number }
type Line = { account_id: string; debit: string; credit: string; cost_center_id: string };
const FREQ: Record<string, [string, string]> = { monthly: ["Monthly", "شهري"], quarterly: ["Quarterly", "ربع سنوي"], yearly: ["Yearly", "سنوي"] };

/** rent, prepaid expenses spread over months, fixed accruals: entered once, posted every period */
export function RecurringEntries() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const list = useApi<Rec[]>("/recurring-journals");
  const gl = useApi<GlAccount[]>("/gl-accounts?postable=1");
  const ccs = useApi<{ id: number; code: string; name: string }[]>("/cost-centers");
  const blank = (): Line => ({ account_id: "", debit: "", credit: "", cost_center_id: "" });
  const [f, setF] = useState<{ name: string; frequency: string; start: string; end: string; lines: Line[] } | null>(null);
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const fin = can("gl-entries", "approve");
  const dr = (f?.lines ?? []).reduce((s, l) => s + (Number(l.debit) || 0), 0), cr = (f?.lines ?? []).reduce((s, l) => s + (Number(l.credit) || 0), 0);
  const go = async (fn: () => Promise<any>, ok: (r: any) => string) => { setError(""); try { const r = await fn(); toast.success(ok(r)); list.reload(); } catch (e: any) { setError(e.message); } };
  const setLine = (i: number, k: keyof Line, v: string) => setF((s) => s && { ...s, lines: s.lines.map((l, j) => (j === i ? { ...l, [k]: v } : l)) });

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Recurring entries", "القيود المتكررة")}</h1>
          <p className="text-muted-foreground mt-1">{T("Rent, a yearly prepayment spread month by month, a fixed accrual: set it up once. \"Post due entries\" posts every month that has come, missed ones included.", "إيجار، أو مصروف مدفوع مقدماً يوزَّع شهرياً، أو استحقاق ثابت: يُعدّ مرة واحدة، و\"ترحيل المستحق\" يرحّل كل شهر حلّ، ومنها الأشهر الفائتة.")}</p>
        </div>
        {fin && <div className="flex gap-2">
          <Button variant="outline" onClick={() => go(() => post("/recurring-journals/run", {}), (r) => `${T("Posted", "تم ترحيل")}: ${r.posted.length}${r.skipped_closed.length ? ` · ${T("skipped (closed)", "متروك (مقفل)")}: ${r.skipped_closed.length}` : ""}`)}>{T("Post due entries", "ترحيل المستحق")}</Button>
          <Button className="gap-2" onClick={() => setF({ name: "", frequency: "monthly", start: today(), end: "", lines: [blank(), blank()] })}><Plus className="h-4 w-4" />{T("New", "جديد")}</Button>
        </div>}
      </div>
      <ErrorBox message={list.error || error} />
      {f && (
        <Card className="p-6 space-y-3">
          <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
            <Field id="re_name" label={T("Name", "الاسم")}><Input id="re_name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} /></Field>
            <Field id="re_freq" label={T("Every", "كل")}><select id="re_freq" className={selectClass} value={f.frequency} onChange={(e) => setF({ ...f, frequency: e.target.value })}>{Object.entries(FREQ).map(([k, v]) => <option key={k} value={k}>{isRTL ? v[1] : v[0]}</option>)}</select></Field>
            <Field id="re_start" label={T("First date", "أول تاريخ")}><Input id="re_start" type="date" value={f.start} onChange={(e) => setF({ ...f, start: e.target.value })} /></Field>
            <Field id="re_end" label={T("Last date (optional)", "آخر تاريخ (اختياري)")}><Input id="re_end" type="date" value={f.end} onChange={(e) => setF({ ...f, end: e.target.value })} /></Field>
          </div>
          {f.lines.map((l, i) => (
            <div key={i} className="grid grid-cols-12 gap-2">
              <select aria-label={`account ${i + 1}`} className={`${selectClass} col-span-5`} value={l.account_id} onChange={(e) => setLine(i, "account_id", e.target.value)}><option value="">{T("Account…", "الحساب…")}</option>{gl.data?.map((a) => <option key={a.id} value={a.id}>{a.code} · {nm(isRTL, a.name_en, a.name_ar)}</option>)}</select>
              <Input aria-label={`debit ${i + 1}`} className="col-span-2" type="number" step="0.01" dir="ltr" placeholder={T("Debit", "مدين")} value={l.debit} onChange={(e) => setLine(i, "debit", e.target.value)} />
              <Input aria-label={`credit ${i + 1}`} className="col-span-2" type="number" step="0.01" dir="ltr" placeholder={T("Credit", "دائن")} value={l.credit} onChange={(e) => setLine(i, "credit", e.target.value)} />
              <select aria-label={`cost centre ${i + 1}`} className={`${selectClass} col-span-3`} value={l.cost_center_id} onChange={(e) => setLine(i, "cost_center_id", e.target.value)}><option value="">{T("No cost centre", "بدون مركز")}</option>{ccs.data?.map((c) => <option key={c.id} value={c.id}>{c.code} · {c.name}</option>)}</select>
            </div>
          ))}
          <div className="flex justify-between items-center">
            <Button variant="outline" size="sm" onClick={() => setF({ ...f, lines: [...f.lines, blank()] })}><Plus className="h-4 w-4" /></Button>
            <span className={`text-sm ${Math.abs(dr - cr) < 0.005 && dr > 0 ? "text-emerald-700" : "text-red-700"}`} dir="ltr">{num(dr)} / {num(cr)}</span>
            <div className="flex gap-2"><Button variant="ghost" onClick={() => setF(null)}>{T("Cancel", "إلغاء")}</Button>
              <Button disabled={!f.name || Math.abs(dr - cr) > 0.004 || dr <= 0} onClick={() => go(() => post("/recurring-journals", { name: f.name, frequency: f.frequency, start_date: f.start, end_date: f.end || undefined, lines: f.lines.filter((l) => l.account_id).map((l) => ({ account_id: Number(l.account_id), debit: Number(l.debit) || 0, credit: Number(l.credit) || 0, cost_center_id: l.cost_center_id ? Number(l.cost_center_id) : undefined })) }).then((r) => { setF(null); return r; }), () => T("Saved", "تم الحفظ"))}>{T("Save", "حفظ")}</Button></div>
          </div>
        </Card>
      )}
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Name", "الاسم")}</TableHead><TableHead className={align}>{T("Every", "كل")}</TableHead><TableHead className={align}>{T("Amount", "المبلغ")}</TableHead>
            <TableHead className={align}>{T("Next", "التالي")}</TableHead><TableHead className={align}>{T("Posted", "المرحّل")}</TableHead><TableHead />
          </TableRow></TableHeader>
          <TableBody>
            {list.data?.map((r) => (
              <TableRow key={r.id} className={r.is_active ? "" : "opacity-60"}>
                <TableCell>{r.name}</TableCell><TableCell>{isRTL ? FREQ[r.frequency][1] : FREQ[r.frequency][0]}</TableCell><TableCell dir="ltr" className="font-mono">{num(r.amount)}</TableCell>
                <TableCell dir="ltr" className="text-sm">{r.is_active ? r.next_date : "—"}{r.end_date ? ` → ${r.end_date}` : ""}</TableCell><TableCell>{r.posted}</TableCell>
                <TableCell>{fin ? <Button size="sm" variant="ghost" onClick={() => go(() => put(`/recurring-journals/${r.id}`, { is_active: !r.is_active }), () => T("Saved", "تم الحفظ"))}>{r.is_active ? T("Stop", "إيقاف") : T("Resume", "استئناف")}</Button> : !r.is_active && <Badge variant="outline">{T("stopped", "متوقف")}</Badge>}</TableCell>
              </TableRow>
            ))}
            {list.data && list.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{T("None yet", "لا يوجد")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>
    </div>
  );
}
