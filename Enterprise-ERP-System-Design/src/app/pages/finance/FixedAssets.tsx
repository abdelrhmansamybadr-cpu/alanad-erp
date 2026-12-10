import { useState } from "react";
import { toast } from "sonner";
import { Plus } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "../../components/ui/dialog";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass } from "../../components/inventory/common";
import { FinanceNav, TreasuryAccount, num, today } from "../../components/finance/common";

interface Asset { id: number; code: string; name: string; category: string | null; acquired_on: string; cost: number; salvage: number; life_months: number; depreciated_months: number; accumulated: number; book_value: number; monthly: number; status: string; disposed_on: string | null; proceeds: number | null }
interface RunRow { id: number; period: string; total: string; assets: number; created_at: string }

export function FixedAssets() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const fin = can("fixed-assets", "approve");
  const assets = useApi<Asset[]>("/fixed-assets");
  const runs = useApi<RunRow[]>("/fixed-assets/runs");
  const banks = useApi<TreasuryAccount[]>("/treasury/accounts");
  const [dlg, setDlg] = useState<Record<string, string> | null>(null);
  const [disp, setDisp] = useState<{ a: Asset; proceeds: string; account_id: string; date: string } | null>(null);
  const [period, setPeriod] = useState(new Date().toLocaleDateString("sv").slice(0, 7));
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const bankList = (banks.data ?? []).filter((a) => a.kind !== "petty" && a.is_active);
  const active = (assets.data ?? []).filter((a) => a.status === "Active");
  const go = async (fn: () => Promise<any>, ok: string | ((r: any) => string), done?: () => void) => {
    setError("");
    try { const r = await fn(); toast.success(typeof ok === "function" ? ok(r) : ok); done?.(); assets.reload(); runs.reload(); } catch (e: any) { setError(e.message); }
  };

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Fixed assets", "الأصول الثابتة")}</h1>
          <p className="text-muted-foreground mt-1">{T("Machines, vehicles, cold-room equipment: bought, depreciated straight-line every month, and sold or written off.", "المعدات والسيارات وتجهيزات التلاجات: تُشترى وتُهلك بالقسط الثابت شهرياً، ثم تُباع أو تُستبعد.")}</p>
        </div>
        {fin && (
          <div className="flex gap-2 items-end">
            <Field id="fa_period" label={T("Depreciate up to", "الإهلاك حتى")}><Input id="fa_period" type="month" value={period} onChange={(e) => setPeriod(e.target.value)} /></Field>
            <Button variant="outline" onClick={() => go(() => post("/fixed-assets/depreciate", { period }), (r) => `${T("Depreciation posted", "تم ترحيل الإهلاك")}: ${num(r.total)}`)}>{T("Run depreciation", "تشغيل الإهلاك")}</Button>
            <Button className="gap-2" onClick={() => setDlg({ name: "", category: "", acquired_on: today(), cost: "", salvage: "", life_months: "60", paid_from: "bank", account_id: String(bankList[0]?.id ?? "") })}><Plus className="h-4 w-4" />{T("New asset", "أصل جديد")}</Button>
          </div>
        )}
      </div>
      <ErrorBox message={assets.error || error} />
      <div className="grid grid-cols-3 gap-4">
        {[[T("Cost", "التكلفة"), active.reduce((s, a) => s + a.cost, 0)], [T("Depreciated", "مجمع الإهلاك"), active.reduce((s, a) => s + a.accumulated, 0)], [T("Book value", "القيمة الدفترية"), active.reduce((s, a) => s + a.book_value, 0)]].map(([k, v]) => (
          <Card key={String(k)} className="p-5"><p className="text-xs text-muted-foreground">{k}</p><p className="text-xl font-bold" dir="ltr">{num(Number(v))}</p></Card>
        ))}
      </div>
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Asset", "الأصل")}</TableHead><TableHead className={align}>{T("Bought", "تاريخ الشراء")}</TableHead>
            <TableHead className={align}>{T("Cost", "التكلفة")}</TableHead><TableHead className={align}>{T("Per month", "شهرياً")}</TableHead>
            <TableHead className={align}>{T("Months done", "الأشهر المهلكة")}</TableHead><TableHead className={align}>{T("Book value", "القيمة الدفترية")}</TableHead><TableHead />
          </TableRow></TableHeader>
          <TableBody>
            {assets.data?.map((a) => (
              <TableRow key={a.id} className={a.status === "Disposed" ? "opacity-60" : ""}>
                <TableCell><span className="font-mono">{a.code}</span> · {a.name}{a.category ? <span className="text-xs text-muted-foreground"> · {a.category}</span> : null}</TableCell>
                <TableCell dir="ltr" className="text-sm">{a.acquired_on}</TableCell>
                <TableCell dir="ltr" className="font-mono">{num(a.cost)}</TableCell>
                <TableCell dir="ltr" className="font-mono">{num(a.monthly)}</TableCell>
                <TableCell>{a.depreciated_months} / {a.life_months}</TableCell>
                <TableCell dir="ltr" className="font-mono">{num(a.book_value)}</TableCell>
                <TableCell>{a.status === "Disposed" ? <Badge variant="outline">{T("Disposed", "مستبعد")} {a.disposed_on}</Badge> : fin && <Button size="sm" variant="outline" onClick={() => setDisp({ a, proceeds: "", account_id: String(bankList[0]?.id ?? ""), date: today() })}>{T("Sell / write off", "بيع / استبعاد")}</Button>}</TableCell>
              </TableRow>
            ))}
            {assets.data && assets.data.length === 0 && <TableRow><TableCell colSpan={7} className="text-center text-muted-foreground">{T("No fixed assets yet", "لا توجد أصول بعد")}</TableCell></TableRow>}
          </TableBody>
        </Table>
        {runs.data && runs.data.length > 0 && <p className="text-xs text-muted-foreground mt-3">{T("Last depreciation run", "آخر تشغيل للإهلاك")}: <span dir="ltr">{runs.data[0].period} · {num(Number(runs.data[0].total))}</span></p>}
      </Card>

      <Dialog open={!!dlg} onOpenChange={(o) => !o && setDlg(null)}>
        <DialogContent>
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); const x = dlg!; go(() => post("/fixed-assets", { ...x, cost: Number(x.cost), salvage: x.salvage ? Number(x.salvage) : 0, life_months: Number(x.life_months), account_id: x.paid_from === "bank" ? Number(x.account_id) : undefined }), T("Asset added", "تمت إضافة الأصل"), () => setDlg(null)); }}>
            <DialogHeader><DialogTitle>{T("New fixed asset", "أصل ثابت جديد")}</DialogTitle></DialogHeader>
            <ErrorBox message={error} />
            <Field id="fa_name" label={T("Name", "الاسم")}><Input id="fa_name" required value={dlg?.name ?? ""} onChange={(e) => setDlg((s) => s && { ...s, name: e.target.value })} /></Field>
            <div className="grid grid-cols-2 gap-3">
              <Field id="fa_cat" label={T("Category", "الفئة")}><Input id="fa_cat" value={dlg?.category ?? ""} onChange={(e) => setDlg((s) => s && { ...s, category: e.target.value })} /></Field>
              <Field id="fa_date" label={T("Bought on", "تاريخ الشراء")}><Input id="fa_date" type="date" max={today()} required value={dlg?.acquired_on ?? ""} onChange={(e) => setDlg((s) => s && { ...s, acquired_on: e.target.value })} /></Field>
              <Field id="fa_cost" label={T("Cost (before VAT)", "التكلفة (قبل الضريبة)")}><Input id="fa_cost" type="number" step="0.01" min="0" required dir="ltr" value={dlg?.cost ?? ""} onChange={(e) => setDlg((s) => s && { ...s, cost: e.target.value })} /></Field>
              <Field id="fa_salv" label={T("Value at the end", "القيمة التخريدية")}><Input id="fa_salv" type="number" step="0.01" min="0" dir="ltr" value={dlg?.salvage ?? ""} onChange={(e) => setDlg((s) => s && { ...s, salvage: e.target.value })} /></Field>
              <Field id="fa_life" label={T("Useful life (months)", "العمر الإنتاجي (أشهر)")}><Input id="fa_life" type="number" min="1" max="600" required dir="ltr" value={dlg?.life_months ?? ""} onChange={(e) => setDlg((s) => s && { ...s, life_months: e.target.value })} /></Field>
              <Field id="fa_paid" label={T("Paid from", "مدفوع من")}>
                <select id="fa_paid" className={selectClass} value={dlg?.paid_from} onChange={(e) => setDlg((s) => s && { ...s, paid_from: e.target.value })}>
                  <option value="bank">{T("Bank / cash", "البنك / النقدية")}</option><option value="payable">{T("On credit (supplier)", "آجل (مورد)")}</option><option value="opening">{T("Already owned (opening balance)", "مملوك سابقاً (رصيد افتتاحي)")}</option>
                </select>
              </Field>
            </div>
            {dlg?.paid_from === "bank" && (
              <Field id="fa_bank" label={T("Account", "الحساب")}>
                <select id="fa_bank" className={selectClass} required value={dlg.account_id} onChange={(e) => setDlg((s) => s && { ...s, account_id: e.target.value })}>{bankList.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select>
              </Field>
            )}
            <DialogFooter><Button type="submit">{T("Add", "إضافة")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!disp} onOpenChange={(o) => !o && setDisp(null)}>
        <DialogContent>
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); const x = disp!; go(() => post(`/fixed-assets/${x.a.id}/dispose`, { date: x.date, proceeds: x.proceeds ? Number(x.proceeds) : 0, account_id: x.proceeds ? Number(x.account_id) : undefined }), (r) => `${T("Disposed; gain / loss", "تم الاستبعاد؛ الربح / الخسارة")}: ${num(r.gain)}`, () => setDisp(null)); }}>
            <DialogHeader><DialogTitle>{disp?.a.code} · {disp?.a.name}</DialogTitle></DialogHeader>
            <ErrorBox message={error} />
            <p className="text-sm">{T("Book value now", "القيمة الدفترية الآن")}: <b dir="ltr">{num(disp?.a.book_value)}</b>. {T("Run depreciation up to this month first.", "شغّل الإهلاك حتى هذا الشهر أولاً.")}</p>
            <div className="grid grid-cols-2 gap-3">
              <Field id="ds_date" label={T("Date", "التاريخ")}><Input id="ds_date" type="date" required value={disp?.date ?? ""} onChange={(e) => setDisp((s) => s && { ...s, date: e.target.value })} /></Field>
              <Field id="ds_amt" label={T("Sold for (0 = written off)", "سعر البيع (0 = استبعاد)")}><Input id="ds_amt" type="number" step="0.01" min="0" dir="ltr" value={disp?.proceeds ?? ""} onChange={(e) => setDisp((s) => s && { ...s, proceeds: e.target.value })} /></Field>
            </div>
            {Number(disp?.proceeds) > 0 && (
              <Field id="ds_bank" label={T("Money received in", "المبلغ استُلم في")}>
                <select id="ds_bank" className={selectClass} value={disp?.account_id} onChange={(e) => setDisp((s) => s && { ...s, account_id: e.target.value })}>{bankList.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select>
              </Field>
            )}
            <DialogFooter><Button type="submit" variant="destructive">{T("Dispose", "استبعاد")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
