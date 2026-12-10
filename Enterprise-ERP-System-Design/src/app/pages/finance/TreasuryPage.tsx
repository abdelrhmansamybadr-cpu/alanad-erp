import { useState } from "react";
import { toast } from "sonner";
import { Plus } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "../../components/ui/tabs";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "../../components/ui/dialog";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass } from "../../components/inventory/common";
import { StatusBadge } from "../../components/procurement/common";
import { FinanceNav, DecideButtons, TreasuryAccount, num, today } from "../../components/finance/common";

interface Transfer { id: number; number: string; date: string; from_name: string; to_name: string; amount: number; reference: string | null; status: string; created_by: number }
interface Cheque { id: number; direction: "in" | "out"; number: string; due_date: string; amount: number; party_name: string; status: string; note: string | null }
interface Movement { rows: { id: number; date: string; number: string; description: string; in: number; out: number; balance: number }[]; opening_balance: number; closing_balance: number }
const KIND: Record<string, [string, string]> = { bank: ["Bank", "بنك"], cash: ["Cash", "نقدية"], petty: ["Petty cash", "عهدة نثرية"] };

export function TreasuryPage() {
  const { isRTL } = useI18n();
  const { me, can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const fin = can("treasury", "approve");
  const accounts = useApi<TreasuryAccount[]>("/treasury/accounts");
  const transfers = useApi<Transfer[]>("/treasury/transfers");
  const cheques = useApi<Cheque[]>("/treasury/cheques");
  const users = useApi<{ id: number; name: string }[]>(fin ? "/users" : null);
  const [newAcct, setNewAcct] = useState<Record<string, string> | null>(null);
  const [trf, setTrf] = useState<Record<string, string> | null>(null);
  const [view, setView] = useState<number | null>(null);
  const [bounce, setBounce] = useState<{ id: number; note: string } | null>(null);
  const [error, setError] = useState("");
  const mv = useApi<Movement>(view ? `/treasury/movements?account_id=${view}&from=${new Date(Date.now() - 31 * 864e5).toLocaleDateString("sv")}&to=${today()}` : null);
  const align = isRTL ? "text-right" : "text-left";
  const act = (list: TreasuryAccount[] | null) => (list ?? []).filter((a) => a.is_active);
  const reload = () => { accounts.reload(); transfers.reload(); cheques.reload(); };
  const run = async (fn: () => Promise<unknown>, ok: string, done?: () => void) => {
    setError("");
    try { await fn(); toast.success(ok); done?.(); reload(); } catch (e: any) { setError(e.message); }
  };

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Banks and cash", "البنوك والنقدية")}</h1>
          <p className="text-muted-foreground mt-1">{T("Every bank, cash box and petty-cash float with its balance from the ledger; transfers between them and the cheques in hand.", "كل حساب بنكي وصندوق نقدي وعهدة نثرية برصيده من الدفاتر، والتحويلات بينها والشيكات.")}</p>
        </div>
        <div className="flex gap-2">
          {can("treasury", "create") && <Button variant="outline" onClick={() => setTrf({ from: "", to: "", amount: "", date: today(), reference: "" })}>{T("New transfer", "تحويل جديد")}</Button>}
          {fin && <Button className="gap-2" onClick={() => setNewAcct({ kind: "bank", name: "", bank_name: "", iban: "", custodian_user_id: "", float_limit: "", opening_balance: "" })}><Plus className="h-4 w-4" />{T("New account", "حساب جديد")}</Button>}
        </div>
      </div>
      <ErrorBox message={accounts.error || error} />
      <Tabs defaultValue="accounts">
        <TabsList>
          <TabsTrigger value="accounts">{T("Accounts", "الحسابات")}</TabsTrigger>
          <TabsTrigger value="transfers">{T("Transfers", "التحويلات")}</TabsTrigger>
          <TabsTrigger value="cheques">{T("Cheques", "الشيكات")}{(cheques.data ?? []).filter((c) => c.status === "In_hand").length > 0 && <Badge className="ms-2 bg-amber-500 hover:bg-amber-500">{(cheques.data ?? []).filter((c) => c.status === "In_hand").length}</Badge>}</TabsTrigger>
        </TabsList>

        <TabsContent value="accounts" className="space-y-4">
          <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
            {act(accounts.data).map((a) => (
              <Card key={a.id} className={`p-5 cursor-pointer hover:shadow-md ${view === a.id ? "ring-2 ring-primary" : ""}`} onClick={() => setView(view === a.id ? null : a.id)}>
                <div className="flex justify-between items-start">
                  <div><p className="font-semibold">{a.name}</p><p className="text-xs text-muted-foreground" dir="ltr">{a.code}{a.iban ? ` · ${a.iban}` : ""}</p></div>
                  <Badge variant="outline">{isRTL ? KIND[a.kind][1] : KIND[a.kind][0]}</Badge>
                </div>
                <p className="text-2xl font-bold mt-3" dir="ltr">{num(a.balance)} <span className="text-sm font-normal">SAR</span></p>
                {a.kind === "petty" && a.float_limit > 0 && <p className="text-xs text-muted-foreground">{T("limit", "الحد")} {num(a.float_limit)}</p>}
                {a.unmatched_lines > 0 && <p className="text-xs text-amber-700">{a.unmatched_lines} {T("bank lines not matched", "سطر بنكي غير مطابق")}</p>}
              </Card>
            ))}
          </div>
          {view && mv.data && (
            <Card className="p-6 overflow-x-auto">
              <p className="text-sm font-medium mb-2">{T("Last 31 days", "آخر 31 يوماً")} · {T("opening", "افتتاحي")} <span dir="ltr">{num(mv.data.opening_balance)}</span></p>
              <Table>
                <TableHeader><TableRow>
                  <TableHead className={align}>{T("Date", "التاريخ")}</TableHead><TableHead className={align}>{T("Entry", "القيد")}</TableHead>
                  <TableHead className={align}>{T("In", "وارد")}</TableHead><TableHead className={align}>{T("Out", "صادر")}</TableHead><TableHead className={align}>{T("Balance", "الرصيد")}</TableHead>
                </TableRow></TableHeader>
                <TableBody>
                  {mv.data.rows.map((r) => (
                    <TableRow key={r.id}>
                      <TableCell dir="ltr" className="text-sm">{r.date}</TableCell>
                      <TableCell className="text-sm"><span className="font-mono">{r.number}</span> · {r.description}</TableCell>
                      <TableCell dir="ltr" className="font-mono text-emerald-700">{r.in ? num(r.in) : ""}</TableCell>
                      <TableCell dir="ltr" className="font-mono text-red-700">{r.out ? num(r.out) : ""}</TableCell>
                      <TableCell dir="ltr" className="font-mono">{num(r.balance)}</TableCell>
                    </TableRow>
                  ))}
                  {mv.data.rows.length === 0 && <TableRow><TableCell colSpan={5} className="text-center text-muted-foreground">{T("No movements", "لا حركات")}</TableCell></TableRow>}
                </TableBody>
              </Table>
            </Card>
          )}
        </TabsContent>

        <TabsContent value="transfers">
          <Card className="p-6 overflow-x-auto">
            <Table>
              <TableHeader><TableRow>
                <TableHead className={align}>{T("Number", "الرقم")}</TableHead><TableHead className={align}>{T("Date", "التاريخ")}</TableHead>
                <TableHead className={align}>{T("From → to", "من ← إلى")}</TableHead><TableHead className={align}>{T("Amount", "المبلغ")}</TableHead>
                <TableHead className={align}>{T("Status", "الحالة")}</TableHead><TableHead />
              </TableRow></TableHeader>
              <TableBody>
                {transfers.data?.map((t) => (
                  <TableRow key={t.id}>
                    <TableCell className="font-mono">{t.number}</TableCell>
                    <TableCell dir="ltr" className="text-sm">{t.date}</TableCell>
                    <TableCell className="text-sm">{t.from_name} → {t.to_name}{t.reference ? ` · ${t.reference}` : ""}</TableCell>
                    <TableCell dir="ltr" className="font-mono">{num(t.amount)}</TableCell>
                    <TableCell><StatusBadge status={t.status} isRTL={isRTL} /></TableCell>
                    <TableCell className="whitespace-nowrap">
                      {t.status === "Pending" && fin && t.created_by !== me?.id && <DecideButtons path={`/treasury/transfers/${t.id}/decide`} isRTL={isRTL} onDone={reload} />}
                      {t.status === "Pending" && t.created_by === me?.id && <span className="text-xs text-muted-foreground">{T("waiting for another person", "بانتظار شخص آخر")}</span>}
                    </TableCell>
                  </TableRow>
                ))}
                {transfers.data && transfers.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{T("No transfers", "لا توجد تحويلات")}</TableCell></TableRow>}
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <TabsContent value="cheques">
          <Card className="p-6 overflow-x-auto">
            <Table>
              <TableHeader><TableRow>
                <TableHead className={align}>{T("Cheque", "الشيك")}</TableHead><TableHead className={align}>{T("From / to", "من / إلى")}</TableHead>
                <TableHead className={align}>{T("Due", "الاستحقاق")}</TableHead><TableHead className={align}>{T("Amount", "المبلغ")}</TableHead>
                <TableHead className={align}>{T("Status", "الحالة")}</TableHead><TableHead />
              </TableRow></TableHeader>
              <TableBody>
                {cheques.data?.map((c) => (
                  <TableRow key={c.id}>
                    <TableCell className="font-mono">{c.direction === "in" ? "↓" : "↑"} {c.number}</TableCell>
                    <TableCell>{c.party_name}</TableCell>
                    <TableCell dir="ltr" className={`text-sm ${c.status === "In_hand" && c.due_date <= today() ? "text-amber-700 font-semibold" : ""}`}>{c.due_date}</TableCell>
                    <TableCell dir="ltr" className="font-mono">{num(c.amount)}</TableCell>
                    <TableCell>{c.status === "In_hand" ? <Badge className="bg-amber-500 hover:bg-amber-500">{T("In hand", "لم يُصرف")}</Badge> : c.status === "Cleared" ? <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("Cleared", "صُرف")}</Badge> : <Badge variant="destructive" title={c.note ?? ""}>{T("Bounced", "مرتجع")}</Badge>}</TableCell>
                    <TableCell className="whitespace-nowrap">
                      {c.status === "In_hand" && fin && (
                        <>
                          <Button size="sm" onClick={() => run(() => post(`/treasury/cheques/${c.id}/decide`, { action: "clear" }), T("Cleared", "تم الصرف"))}>{T("Cleared", "صُرف")}</Button>{" "}
                          <Button size="sm" variant="outline" onClick={() => setBounce({ id: c.id, note: "" })}>{T("Bounced", "مرتجع")}</Button>
                        </>
                      )}
                    </TableCell>
                  </TableRow>
                ))}
                {cheques.data && cheques.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{T("No cheques", "لا توجد شيكات")}</TableCell></TableRow>}
              </TableBody>
            </Table>
          </Card>
        </TabsContent>
      </Tabs>

      <Dialog open={!!newAcct} onOpenChange={(o) => !o && setNewAcct(null)}>
        <DialogContent>
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); const a = newAcct!; run(() => post("/treasury/accounts", { ...a, custodian_user_id: a.custodian_user_id ? Number(a.custodian_user_id) : undefined, float_limit: a.float_limit || undefined, opening_balance: a.opening_balance || undefined, iban: a.iban || undefined }), T("Account added", "تمت إضافة الحساب"), () => setNewAcct(null)); }}>
            <DialogHeader><DialogTitle>{T("New bank / cash account", "حساب بنكي أو نقدي جديد")}</DialogTitle></DialogHeader>
            <ErrorBox message={error} />
            <Field id="ta_kind" label={T("Kind", "النوع")}>
              <select id="ta_kind" className={selectClass} value={newAcct?.kind} onChange={(e) => setNewAcct((s) => s && { ...s, kind: e.target.value })}>
                {Object.entries(KIND).map(([k, v]) => <option key={k} value={k}>{isRTL ? v[1] : v[0]}</option>)}
              </select>
            </Field>
            <Field id="ta_name" label={T("Name", "الاسم")}><Input id="ta_name" required value={newAcct?.name ?? ""} onChange={(e) => setNewAcct((s) => s && { ...s, name: e.target.value })} /></Field>
            {newAcct?.kind === "bank" && <>
              <Field id="ta_bank" label={T("Bank", "البنك")}><Input id="ta_bank" value={newAcct.bank_name} onChange={(e) => setNewAcct((s) => s && { ...s, bank_name: e.target.value })} /></Field>
              <Field id="ta_iban" label="IBAN"><Input id="ta_iban" dir="ltr" placeholder="SA.." value={newAcct.iban} onChange={(e) => setNewAcct((s) => s && { ...s, iban: e.target.value })} /></Field>
            </>}
            {newAcct?.kind === "petty" && <>
              <Field id="ta_cust" label={T("Held by", "المسؤول عن العهدة")}>
                {users.data ? (
                  <select id="ta_cust" className={selectClass} required value={newAcct.custodian_user_id} onChange={(e) => setNewAcct((s) => s && { ...s, custodian_user_id: e.target.value })}>
                    <option value="">{T("Choose…", "اختر…")}</option>{users.data.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
                  </select>
                ) : <Input id="ta_cust" type="number" required placeholder={T("user number", "رقم المستخدم")} value={newAcct.custodian_user_id} onChange={(e) => setNewAcct((s) => s && { ...s, custodian_user_id: e.target.value })} />}
              </Field>
              <Field id="ta_limit" label={T("Most it may hold (SAR)", "الحد الأقصى (ريال)")}><Input id="ta_limit" type="number" step="0.01" dir="ltr" value={newAcct.float_limit} onChange={(e) => setNewAcct((s) => s && { ...s, float_limit: e.target.value })} /></Field>
            </>}
            <Field id="ta_open" label={T("Opening balance (optional)", "الرصيد الافتتاحي (اختياري)")}><Input id="ta_open" type="number" step="0.01" dir="ltr" value={newAcct?.opening_balance ?? ""} onChange={(e) => setNewAcct((s) => s && { ...s, opening_balance: e.target.value })} /></Field>
            <DialogFooter><Button type="submit">{T("Add", "إضافة")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!trf} onOpenChange={(o) => !o && setTrf(null)}>
        <DialogContent>
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); const t = trf!; run(() => post("/treasury/transfers", { from_account_id: Number(t.from), to_account_id: Number(t.to), amount: Number(t.amount), date: t.date, reference: t.reference || undefined }), T("Transfer entered", "تم إدخال التحويل"), () => setTrf(null)); }}>
            <DialogHeader><DialogTitle>{T("Transfer between accounts", "تحويل بين الحسابات")}</DialogTitle></DialogHeader>
            <ErrorBox message={error} />
            {(["from", "to"] as const).map((k) => (
              <Field key={k} id={`tr_${k}`} label={k === "from" ? T("From", "من") : T("To", "إلى")}>
                <select id={`tr_${k}`} className={selectClass} required value={trf?.[k] ?? ""} onChange={(e) => setTrf((s) => s && { ...s, [k]: e.target.value })}>
                  <option value="">{T("Choose…", "اختر…")}</option>{act(accounts.data).map((a) => <option key={a.id} value={a.id}>{a.name} ({num(a.balance)})</option>)}
                </select>
              </Field>
            ))}
            <div className="grid grid-cols-2 gap-3">
              <Field id="tr_amt" label={T("Amount", "المبلغ")}><Input id="tr_amt" type="number" step="0.01" min="0" required dir="ltr" value={trf?.amount ?? ""} onChange={(e) => setTrf((s) => s && { ...s, amount: e.target.value })} /></Field>
              <Field id="tr_date" label={T("Date", "التاريخ")}><Input id="tr_date" type="date" required value={trf?.date ?? ""} onChange={(e) => setTrf((s) => s && { ...s, date: e.target.value })} /></Field>
            </div>
            <Field id="tr_ref" label={T("Reference", "المرجع")}><Input id="tr_ref" dir="ltr" value={trf?.reference ?? ""} onChange={(e) => setTrf((s) => s && { ...s, reference: e.target.value })} /></Field>
            <DialogFooter><Button type="submit">{T("Enter transfer", "إدخال التحويل")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!bounce} onOpenChange={(o) => !o && setBounce(null)}>
        <DialogContent>
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); run(() => post(`/treasury/cheques/${bounce!.id}/decide`, { action: "bounce", note: bounce!.note }), T("Marked as bounced", "سُجّل كمرتجع"), () => setBounce(null)); }}>
            <DialogHeader><DialogTitle>{T("Cheque bounced", "شيك مرتجع")}</DialogTitle></DialogHeader>
            <p className="text-sm text-muted-foreground">{T("The customer will owe the amount again (or we will owe the supplier again) and the invoices re-open.", "سيعود المبلغ ديناً على العميل (أو للمورد) وتُفتح الفواتير من جديد.")}</p>
            <Field id="bn_note" label={T("Why", "السبب")}><Input id="bn_note" required value={bounce?.note ?? ""} onChange={(e) => setBounce((s) => s && { ...s, note: e.target.value })} /></Field>
            <DialogFooter><Button type="submit" variant="destructive">{T("Mark as bounced", "تسجيل كمرتجع")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
