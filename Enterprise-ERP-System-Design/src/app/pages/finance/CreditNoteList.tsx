import { useState } from "react";
import { toast } from "sonner";
import { Plus } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "../../components/ui/dialog";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { API_BASE, tokenStorage } from "../../services/api";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { StatusBadge, money } from "../../components/procurement/common";
import { FinanceNav, Reason, financeReasons } from "../../components/finance/common";

interface Note { id: number; number: string; invoice_id: number; invoice_number: string; customer_name: string; kind: string; reason: string; subtotal: number; vat_amount: number; total: number; status: string; created_by: number; issued_at: string | null }
interface SalesInv { id: number; number: string; customer_name: string; total: number; issued_at: string }
interface RoomLine { id: number; item_name: string; grade: string | null; kg: number; price_per_kg: number; amount: number; room: number }
interface Room { invoice: { id: number; number: string; customer_name: string; vat_rate: number; total: number; open_amount: number }; lines: RoomLine[] }
type Draft = { invoice_id: string; kind: "allowance" | "return"; reason: string; by: "amount" | "kg"; values: Record<number, string>; restock?: string };

export function CreditNoteList() {
  const { isRTL } = useI18n();
  const { me, can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const list = useApi<Note[]>("/ar-credit-notes");
  const invoices = useApi<SalesInv[]>("/sales-invoices");
  const reasons = financeReasons(useApi<Reason[]>("/reject-reasons").data);
  const [dlg, setDlg] = useState<Draft | null>(null);
  const [rej, setRej] = useState<{ id: number; code: string; note: string } | null>(null);
  const [error, setError] = useState("");
  const rooms = useApi<{ id: number; code: string; name: string }[]>(dlg?.kind === "return" ? "/cold-rooms" : null);
  const room = useApi<Room>(dlg?.invoice_id ? `/ar-credit-notes/room?invoice_id=${dlg.invoice_id}` : null);
  const align = isRTL ? "text-right" : "text-left";
  const lineAmount = (l: RoomLine) => {
    const v = Number(dlg?.values[l.id]) || 0;
    return dlg?.by === "kg" ? Math.round(v * l.price_per_kg * 100) / 100 : v;
  };
  const sub = (room.data?.lines ?? []).reduce((s, l) => s + lineAmount(l), 0);
  const vat = Math.round(sub * (room.data?.invoice.vat_rate ?? 0)) / 100;
  const tooMuch = (room.data?.lines ?? []).some((l) => lineAmount(l) > l.room + 0.004);

  const run = async (fn: () => Promise<unknown>, ok: string) => {
    setError("");
    try { await fn(); toast.success(ok); await list.reload(); } catch (e: any) { setError(e.message); list.reload(); }
  };
  const create = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!dlg) return;
    const lines = Object.entries(dlg.values).filter(([, v]) => Number(v) > 0).map(([id, v]) => (dlg.by === "kg" ? { invoice_line_id: Number(id), kg: Number(v) } : { invoice_line_id: Number(id), amount: Number(v) }));
    setError("");
    try {
      await post("/ar-credit-notes", { invoice_id: Number(dlg.invoice_id), kind: dlg.kind, reason: dlg.reason, lines, restock_cold_room_id: dlg.kind === "return" && dlg.by === "kg" && dlg.restock ? Number(dlg.restock) : undefined });
      toast.success(T("Credit note entered, waiting for approval", "تم إدخال الإشعار الدائن وبانتظار الاعتماد"));
      setDlg(null);
      list.reload();
    } catch (err: any) { setError(err.message); }
  };
  const xml = async (n: Note) => {
    const r = await fetch(`${API_BASE}/ar-credit-notes/${n.id}/xml`, { headers: { Authorization: `Bearer ${tokenStorage.get()}`, ...(tokenStorage.getCompany() ? { "X-Company-Id": String(tokenStorage.getCompany()) } : {}) } });
    if (!r.ok) { toast.error(T("The XML could not be downloaded", "تعذر تنزيل ملف XML")); return; }
    const a = document.createElement("a"); a.href = URL.createObjectURL(await r.blob()); a.download = `${n.number}.xml`; a.click();
  };

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Credit notes", "الإشعارات الدائنة")}</h1>
          <p className="text-muted-foreground mt-1">{T("Returns and price allowances on a sales invoice. Once another person approves, the ZATCA credit note is issued and the customer's balance goes down.", "مرتجعات وخصومات على فاتورة مبيعات. بعد اعتماد شخص آخر يصدر الإشعار الدائن الإلكتروني (زاتكا) وينخفض رصيد العميل.")}</p>
        </div>
        {can("ar-credit-notes", "create") && <Button className="gap-2" onClick={() => setDlg({ invoice_id: "", kind: "allowance", reason: "", by: "amount", values: {} })} data-testid="new-credit-note"><Plus className="h-4 w-4" />{T("New credit note", "إشعار دائن جديد")}</Button>}
      </div>
      <ErrorBox message={list.error || error} />
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead className={align}>{T("Number", "الرقم")}</TableHead>
              <TableHead className={align}>{T("Invoice", "الفاتورة")}</TableHead>
              <TableHead className={align}>{T("Customer", "العميل")}</TableHead>
              <TableHead className={align}>{T("Why", "السبب")}</TableHead>
              <TableHead className={align}>{T("Total", "الإجمالي")}</TableHead>
              <TableHead className={align}>{T("Status", "الحالة")}</TableHead>
              <TableHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.data?.map((n) => (
              <TableRow key={n.id}>
                <TableCell className="font-mono">{n.number}</TableCell>
                <TableCell className="font-mono text-sm">{n.invoice_number}</TableCell>
                <TableCell>{n.customer_name}</TableCell>
                <TableCell className="text-sm max-w-xs truncate" title={n.reason}>{n.kind === "return" ? T("Return", "مرتجع") : T("Allowance", "خصم")} · {n.reason}</TableCell>
                <TableCell dir="ltr" className="font-mono text-sm">{money(n.total)}</TableCell>
                <TableCell><StatusBadge status={n.status} isRTL={isRTL} /></TableCell>
                <TableCell className="whitespace-nowrap">
                  {n.status === "Pending" && n.created_by !== me?.id && can("ar-credit-notes", "approve") && (
                    <>
                      <Button size="sm" onClick={() => run(() => post(`/ar-credit-notes/${n.id}/decide`, { action: "approve" }), T("Approved and issued", "تم الاعتماد والإصدار"))}>{T("Approve", "اعتماد")}</Button>{" "}
                      <Button size="sm" variant="outline" onClick={() => setRej({ id: n.id, code: reasons[0]?.code ?? "", note: "" })}>{T("Reject", "رفض")}</Button>
                    </>
                  )}
                  {n.status === "Pending" && n.created_by === me?.id && <span className="text-xs text-muted-foreground">{T("waiting for another person", "بانتظار شخص آخر")}</span>}
                  {n.status === "Approved" && <Button size="sm" variant="outline" onClick={() => xml(n)}>{T("XML", "XML")}</Button>}
                </TableCell>
              </TableRow>
            ))}
            {list.data && list.data.length === 0 && <TableRow><TableCell colSpan={7} className="text-center text-muted-foreground">{T("No credit notes", "لا توجد إشعارات دائنة")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>

      <Dialog open={!!dlg} onOpenChange={(o) => !o && setDlg(null)}>
        <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
          <form onSubmit={create} className="space-y-4">
            <DialogHeader><DialogTitle>{T("New credit note", "إشعار دائن جديد")}</DialogTitle></DialogHeader>
            <ErrorBox message={error} />
            <Field id="cn_inv" label={T("Sales invoice", "فاتورة المبيعات")}>
              <select id="cn_inv" className={selectClass} required value={dlg?.invoice_id ?? ""} onChange={(e) => setDlg((s) => s && { ...s, invoice_id: e.target.value, values: {} })}>
                <option value="">{T("Choose…", "اختر…")}</option>
                {invoices.data?.map((i) => <option key={i.id} value={i.id}>{i.number} · {i.customer_name} · {money(i.total)}</option>)}
              </select>
            </Field>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <Field id="cn_kind" label={T("Kind", "النوع")}>
                <select id="cn_kind" className={selectClass} value={dlg?.kind ?? "allowance"} onChange={(e) => setDlg((s) => s && { ...s, kind: e.target.value as Draft["kind"], by: e.target.value === "return" ? "kg" : "amount", values: {} })}>
                  <option value="allowance">{T("Price allowance (low quality, late…)", "خصم على السعر (جودة منخفضة، تأخير…)")}</option>
                  <option value="return">{T("Goods returned", "بضاعة مرتجعة")}</option>
                </select>
              </Field>
              <Field id="cn_by" label={T("Enter per line", "أدخل لكل بند")}>
                <select id="cn_by" className={selectClass} value={dlg?.by ?? "amount"} onChange={(e) => setDlg((s) => s && { ...s, by: e.target.value as Draft["by"], values: {} })}>
                  <option value="amount">{T("Amount (SAR, before VAT)", "المبلغ (ريال، قبل الضريبة)")}</option>
                  <option value="kg">{T("Kilograms at the invoiced price", "كيلوجرامات بسعر الفاتورة")}</option>
                </select>
              </Field>
            </div>
            {dlg?.kind === "return" && dlg.by === "kg" && (
              <Field id="cn_room" label={T("Goods still good? Put them back in", "البضاعة سليمة؟ أعدها إلى")}>
                <select id="cn_room" className={selectClass} value={dlg.restock ?? ""} onChange={(e) => setDlg((s) => s && { ...s, restock: e.target.value })}>
                  <option value="">{T("No: discarded (waste)", "لا: تُعدم (هالك)")}</option>{rooms.data?.map((r) => <option key={r.id} value={r.id}>{r.code} · {r.name}</option>)}
                </select>
              </Field>
            )}
            <Field id="cn_reason" label={T("Why (printed on the e-invoice)", "السبب (يُطبع على الفاتورة الإلكترونية)")}><Input id="cn_reason" required value={dlg?.reason ?? ""} onChange={(e) => setDlg((s) => s && { ...s, reason: e.target.value })} /></Field>
            {room.data && (
              <div className="space-y-2">
                {room.data.lines.map((l) => (
                  <div key={l.id} className="flex items-center gap-3 text-sm">
                    <span className="flex-1">{l.item_name}{l.grade ? ` (${l.grade})` : ""} · <span dir="ltr">{l.kg} kg × {l.price_per_kg}</span></span>
                    <span className="text-muted-foreground" dir="ltr">{T("can credit", "المتاح")} {l.room.toFixed(2)}</span>
                    <Input aria-label={`credit ${l.item_name}`} className={`w-28 ${lineAmount(l) > l.room + 0.004 ? "border-red-500" : ""}`} type="number" step={dlg?.by === "kg" ? "0.001" : "0.01"} min="0" dir="ltr"
                      value={dlg?.values[l.id] ?? ""} onChange={(e) => setDlg((s) => s && { ...s, values: { ...s.values, [l.id]: e.target.value } })} />
                  </div>
                ))}
                <p className="text-sm text-end" dir="ltr">{sub.toFixed(2)} + VAT {vat.toFixed(2)} = <b>{(sub + vat).toFixed(2)}</b> SAR</p>
              </div>
            )}
            <DialogFooter><Button type="submit" disabled={sub <= 0 || tooMuch}>{T("Enter credit note", "إدخال الإشعار")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={!!rej} onOpenChange={(o) => !o && setRej(null)}>
        <DialogContent>
          <form onSubmit={(e) => { e.preventDefault(); run(() => post(`/ar-credit-notes/${rej!.id}/decide`, { action: "reject", reason_code: rej!.code, note: rej!.note || undefined }), T("Rejected", "تم الرفض")); setRej(null); }} className="space-y-4">
            <DialogHeader><DialogTitle>{T("Reject the credit note", "رفض الإشعار الدائن")}</DialogTitle></DialogHeader>
            <Field id="cr_code" label={T("Reason", "السبب")}>
              <select id="cr_code" className={selectClass} required value={rej?.code ?? ""} onChange={(e) => setRej((s) => s && { ...s, code: e.target.value })}>
                {reasons.map((r) => <option key={r.code} value={r.code}>{nm(isRTL, r.name_en, r.name_ar)}</option>)}
              </select>
            </Field>
            <Field id="cr_note" label={T("Note", "ملاحظة")}><Input id="cr_note" value={rej?.note ?? ""} onChange={(e) => setRej((s) => s && { ...s, note: e.target.value })} /></Field>
            <DialogFooter><Button type="submit">{T("Reject", "رفض")}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
