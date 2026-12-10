import { useState } from "react";
import { toast } from "sonner";
import { Upload } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "../../components/ui/dialog";
import { useI18n } from "../../context/I18nContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { FinanceNav, TreasuryAccount, GlAccount, num, parseStatementCsv } from "../../components/finance/common";

interface StmtRow { id: number; number: string; account_name: string; period_from: string; period_to: string; closing_balance: string | null; lines_count: number; unmatched: number }
interface Line { id: number; date: string; description: string | null; reference: string | null; amount: number; status: string; entry_number: string | null }
interface BookLine { id: number; date: string; number: string; description: string; amount: number }
interface Stmt { id: number; number: string; account_name: string; period_from: string; period_to: string; closing_balance: number | null; book_balance: number; difference: number | null; unmatched: number; lines: Line[]; open_book_lines: BookLine[] }

export function BankReconciliation() {
  const { isRTL } = useI18n();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const accounts = useApi<TreasuryAccount[]>("/treasury/accounts");
  const list = useApi<StmtRow[]>("/treasury/statements");
  const gl = useApi<GlAccount[]>("/gl-accounts?postable=1");
  const [open, setOpen] = useState<number | null>(null);
  const st = useApi<Stmt>(open ? `/treasury/statements/${open}` : null);
  const [imp, setImp] = useState<{ account_id: string; closing: string; file: string; lines: ReturnType<typeof parseStatementCsv> } | null>(null);
  const [adj, setAdj] = useState<{ line: Line; account_id: string; memo: string } | null>(null);
  const [match, setMatch] = useState<Line | null>(null);
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const banks = (accounts.data ?? []).filter((a) => a.kind !== "petty" && a.is_active);
  const refresh = () => { st.reload(); list.reload(); };
  const run = async (fn: () => Promise<unknown>, ok: string, done?: () => void) => {
    setError("");
    try { await fn(); toast.success(ok); done?.(); refresh(); } catch (e: any) { setError(e.message); }
  };
  const readFile = (f: File | undefined) => {
    if (!f) return;
    const r = new FileReader();
    r.onload = () => setImp((s) => s && { ...s, file: f.name, lines: parseStatementCsv(String(r.result)) });
    r.readAsText(f);
  };

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Bank reconciliation", "مطابقة كشف البنك")}</h1>
          <p className="text-muted-foreground mt-1">{T("Import the bank statement (Excel saved as CSV). Lines are matched to the books by amount and date; what the bank booked and we did not (fees, interest) is booked here as an adjustment.", "استورد كشف البنك (ملف Excel محفوظ CSV). تُطابق الأسطر مع القيود بالمبلغ والتاريخ، وما سجله البنك ولم نسجله (عمولات، فوائد) يُقيَّد هنا كتسوية.")}</p>
        </div>
        <Button className="gap-2" onClick={() => setImp({ account_id: String(banks[0]?.id ?? ""), closing: "", file: "", lines: [] })}><Upload className="h-4 w-4" />{T("Import statement", "استيراد كشف")}</Button>
      </div>
      <ErrorBox message={list.error || error} />
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Statement", "الكشف")}</TableHead><TableHead className={align}>{T("Account", "الحساب")}</TableHead>
            <TableHead className={align}>{T("Period", "الفترة")}</TableHead><TableHead className={align}>{T("Lines", "الأسطر")}</TableHead><TableHead className={align}>{T("Not matched", "غير مطابق")}</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            {list.data?.map((s) => (
              <TableRow key={s.id} className={`cursor-pointer ${open === s.id ? "bg-muted" : ""}`} onClick={() => setOpen(s.id)}>
                <TableCell className="font-mono">{s.number}</TableCell><TableCell>{s.account_name}</TableCell>
                <TableCell dir="ltr" className="text-sm">{s.period_from} → {s.period_to}</TableCell><TableCell>{s.lines_count}</TableCell>
                <TableCell>{s.unmatched ? <Badge className="bg-amber-500 hover:bg-amber-500">{s.unmatched}</Badge> : <Badge className="bg-emerald-600 hover:bg-emerald-600">0</Badge>}</TableCell>
              </TableRow>
            ))}
            {list.data && list.data.length === 0 && <TableRow><TableCell colSpan={5} className="text-center text-muted-foreground">{T("No statements imported yet", "لم يُستورد أي كشف بعد")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>

      {st.data && (
        <Card className="p-6 space-y-4 overflow-x-auto">
          <div className="flex flex-wrap gap-6 text-sm">
            <span><b>{st.data.number}</b> · {st.data.account_name}</span>
            <span>{T("Bank closing", "رصيد البنك")}: <b dir="ltr">{st.data.closing_balance !== null ? num(st.data.closing_balance) : "—"}</b></span>
            <span>{T("Books", "الدفاتر")}: <b dir="ltr">{num(st.data.book_balance)}</b></span>
            {st.data.difference !== null && <span className={Math.abs(st.data.difference) < 0.005 ? "text-emerald-700" : "text-red-700"}>{T("Difference", "الفرق")}: <b dir="ltr">{num(st.data.difference)}</b></span>}
            <Button size="sm" variant="outline" onClick={() => run(() => post(`/treasury/statements/${st.data!.id}/automatch`, {}), T("Matched again", "أعيدت المطابقة"))}>{T("Match automatically", "مطابقة تلقائية")}</Button>
          </div>
          <Table>
            <TableHeader><TableRow>
              <TableHead className={align}>{T("Date", "التاريخ")}</TableHead><TableHead className={align}>{T("Bank line", "سطر البنك")}</TableHead>
              <TableHead className={align}>{T("Amount", "المبلغ")}</TableHead><TableHead className={align}>{T("Matched to", "مطابق مع")}</TableHead><TableHead />
            </TableRow></TableHeader>
            <TableBody>
              {st.data.lines.map((l) => (
                <TableRow key={l.id} className={l.status === "Unmatched" ? "bg-amber-50" : ""}>
                  <TableCell dir="ltr" className="text-sm">{l.date}</TableCell>
                  <TableCell className="text-sm">{l.description}{l.reference ? ` · ${l.reference}` : ""}</TableCell>
                  <TableCell dir="ltr" className={`font-mono ${l.amount < 0 ? "text-red-700" : "text-emerald-700"}`}>{num(l.amount)}</TableCell>
                  <TableCell className="text-sm font-mono">{l.entry_number ?? "—"}{l.status === "Adjusted" ? ` (${T("adjustment", "تسوية")})` : ""}</TableCell>
                  <TableCell className="whitespace-nowrap">
                    {l.status === "Unmatched" && <>
                      <Button size="sm" variant="outline" onClick={() => setMatch(l)}>{T("Match", "مطابقة")}</Button>{" "}
                      <Button size="sm" onClick={() => setAdj({ line: l, account_id: String(gl.data?.find((a) => a.system_key === "bank_charges")?.id ?? ""), memo: l.description ?? "" })}>{T("Book it", "تسوية")}</Button>
                    </>}
                    {l.status === "Matched" && <Button size="sm" variant="ghost" onClick={() => run(() => post(`/treasury/statement-lines/${l.id}/unmatch`, {}), T("Unmatched", "أُلغيت المطابقة"))}>{T("Unmatch", "إلغاء")}</Button>}
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
          {st.data.open_book_lines.length > 0 && (
            <div className="text-sm">
              <p className="font-medium mb-1">{T("In the books but not (yet) on a bank statement", "في الدفاتر ولم يظهر في كشف البنك (بعد)")}</p>
              {st.data.open_book_lines.slice(0, 20).map((b) => <p key={b.id} dir="ltr" className="text-muted-foreground">{b.date} · {b.number} · {b.description} · {num(b.amount)}</p>)}
            </div>
          )}
        </Card>
      )}

      <Dialog open={!!imp} onOpenChange={(o) => !o && setImp(null)}>
        <DialogContent className="sm:max-w-2xl max-h-[90vh] overflow-y-auto">
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); const i = imp!; run(async () => { const r = await post<Stmt>("/treasury/statements", { account_id: Number(i.account_id), closing_balance: i.closing === "" ? undefined : Number(i.closing), file_name: i.file, lines: i.lines }); setOpen(r.id); }, T("Statement imported", "تم استيراد الكشف"), () => setImp(null)); }}>
            <DialogHeader><DialogTitle>{T("Import a bank statement", "استيراد كشف بنك")}</DialogTitle></DialogHeader>
            <ErrorBox message={error} />
            <Field id="im_acct" label={T("Bank account", "الحساب البنكي")}>
              <select id="im_acct" className={selectClass} required value={imp?.account_id ?? ""} onChange={(e) => setImp((s) => s && { ...s, account_id: e.target.value })}>
                {banks.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
              </select>
            </Field>
            <Field id="im_file" label={T("CSV file: date, description, reference, amount (or debit, credit)", "ملف CSV: التاريخ، البيان، المرجع، المبلغ (أو مدين، دائن)")}><Input id="im_file" type="file" accept=".csv,text/csv" onChange={(e) => readFile(e.target.files?.[0])} /></Field>
            <Field id="im_close" label={T("Closing balance on the statement (optional)", "الرصيد الختامي في الكشف (اختياري)")}><Input id="im_close" type="number" step="0.01" dir="ltr" value={imp?.closing ?? ""} onChange={(e) => setImp((s) => s && { ...s, closing: e.target.value })} /></Field>
            {imp && imp.lines.length > 0 && <p className="text-sm">{imp.lines.length} {T("lines read", "سطراً")} · {T("in", "وارد")} <span dir="ltr">{num(imp.lines.filter((l) => l.amount > 0).reduce((s, l) => s + l.amount, 0))}</span> · {T("out", "صادر")} <span dir="ltr">{num(imp.lines.filter((l) => l.amount < 0).reduce((s, l) => s + l.amount, 0))}</span></p>}
            <DialogFooter><Button type="submit" disabled={!imp?.lines.length}>{T("Import and match", "استيراد ومطابقة")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!adj} onOpenChange={(o) => !o && setAdj(null)}>
        <DialogContent>
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); run(() => post(`/treasury/statement-lines/${adj!.line.id}/adjust`, { account_id: Number(adj!.account_id), memo: adj!.memo }), T("Booked", "تم القيد"), () => setAdj(null)); }}>
            <DialogHeader><DialogTitle>{T("Book a bank line", "قيد سطر بنكي")} <span dir="ltr">({num(adj?.line.amount)})</span></DialogTitle></DialogHeader>
            <Field id="aj_acct" label={T("Other side (for example bank charges)", "الطرف الآخر (مثلاً عمولات بنكية)")}>
              <select id="aj_acct" className={selectClass} required value={adj?.account_id ?? ""} onChange={(e) => setAdj((s) => s && { ...s, account_id: e.target.value })}>
                <option value="">{T("Choose…", "اختر…")}</option>{gl.data?.map((a) => <option key={a.id} value={a.id}>{a.code} · {nm(isRTL, a.name_en, a.name_ar)}</option>)}
              </select>
            </Field>
            <Field id="aj_memo" label={T("Description", "البيان")}><Input id="aj_memo" value={adj?.memo ?? ""} onChange={(e) => setAdj((s) => s && { ...s, memo: e.target.value })} /></Field>
            <DialogFooter><Button type="submit">{T("Book", "قيد")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!match} onOpenChange={(o) => !o && setMatch(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{T("Match with a book line of the same amount", "مطابقة مع قيد بنفس المبلغ")} <span dir="ltr">({num(match?.amount)})</span></DialogTitle></DialogHeader>
          <div className="space-y-2 text-sm">
            {(st.data?.open_book_lines ?? []).filter((b) => Math.abs(b.amount - (match?.amount ?? 0)) < 0.005).map((b) => (
              <button key={b.id} className="w-full text-start border rounded p-2 hover:bg-muted" onClick={() => run(() => post(`/treasury/statement-lines/${match!.id}/match`, { gl_line_id: b.id }), T("Matched", "تمت المطابقة"), () => setMatch(null))}>
                <span dir="ltr">{b.date} · {b.number} · {b.description}</span>
              </button>
            ))}
            {(st.data?.open_book_lines ?? []).filter((b) => Math.abs(b.amount - (match?.amount ?? 0)) < 0.005).length === 0 && <p className="text-muted-foreground">{T("No book line with this amount: book it as an adjustment instead.", "لا يوجد قيد بهذا المبلغ: سجّله كتسوية.")}</p>}
          </div>
        </DialogContent>
      </Dialog>
    </div>
  );
}
