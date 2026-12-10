import { useEffect, useRef, useState } from "react";
import { Link, useNavigate } from "react-router";
import { toast } from "sonner";
import { Mail, Upload, Plus } from "lucide-react";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, selectClass } from "../../components/inventory/common";
import { SalesNav } from "../../components/sales/SalesNav";

interface Row { id: number; number: string; source: string; customer_name: string | null; email_from: string | null; email_subject: string | null; received_at: string; extraction: string; customer_ref: string | null;
  delivery_date: string | null; status: string; store_status: string | null; lines_count: number; total_kg: number; unmatched: number }
export const IO_STATUS: Record<string, [string, string, string]> = {
  New: ["To review", "بانتظار المراجعة", "bg-amber-500 hover:bg-amber-500"], Confirmed: ["Confirmed", "مؤكدة", "bg-emerald-600 hover:bg-emerald-600"], Rejected: ["Not accepted", "مرفوضة", "bg-red-600 hover:bg-red-600"],
  Waiting: ["Store to check", "بانتظار المخزن", "bg-sky-600 hover:bg-sky-600"], Sent: ["Sent to purchasing", "أُرسلت للمشتريات", "bg-violet-600 hover:bg-violet-600"], Covered: ["All in stock", "متوفرة بالكامل", "bg-teal-700 hover:bg-teal-700"],
};
const SRC: Record<string, [string, string]> = { email: ["E-mail", "بريد"], upload: ["Uploaded", "مرفوع"], manual: ["Typed", "يدوي"] };

/** client orders that came by e-mail (or were uploaded): what waits for review, for the store, and what is done */
export function InboundOrders() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const nav = useNavigate();
  const [filter, setFilter] = useState("New");
  const list = useApi<Row[]>(`/inbound-orders${filter === "Waiting" ? "?store_status=Waiting" : filter ? `?status=${filter}` : ""}`);
  const customers = useApi<{ id: number; name: string }[]>(can("inbound-orders", "create") ? "/customers" : null);
  const [cust, setCust] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const file = useRef<HTMLInputElement>(null);
  const align = isRTL ? "text-right" : "text-left";
  const reviewer = can("inbound-orders", "create");

  const fetchMail = async (quiet = false) => {
    setBusy(true);
    try { const r = await post<{ configured: boolean; created: number[]; checked?: number; message?: string }>("/inbound-orders/fetch-mail", {});
      if (!quiet) toast.success(r.configured ? `${T("Checked", "تم الفحص")}: ${r.checked ?? 0} · ${T("new orders", "طلبيات جديدة")}: ${r.created.length}` : T("The orders mailbox is not set up yet (Order set-up)", "لم يُضبط صندوق الطلبيات بعد (إعداد الطلبيات)"));
      if (r.created.length) list.reload();
    } catch (e: any) { if (!quiet) setError(e.message); } finally { setBusy(false); }
  };
  useEffect(() => { if (reviewer) fetchMail(true); }, []);   // eslint-disable-line react-hooks/exhaustive-deps
  const upload = (f: File | undefined) => {
    if (!f) return;
    const r = new FileReader();
    r.onload = async () => {
      setBusy(true); setError("");
      try { const d = await post<{ id: number }>("/inbound-orders/upload", { file_base64: String(r.result).split(",")[1], file_name: f.name, customer_id: cust ? Number(cust) : undefined }); toast.success(T("Read: review it now", "تمت القراءة: راجعها الآن")); nav(`/sales/inbound/${d.id}`); }
      catch (e: any) { setError(e.message); } finally { setBusy(false); if (file.current) file.current.value = ""; }
    };
    r.readAsDataURL(f);
  };
  const manual = async () => {
    if (!cust) { setError(T("Choose the customer first", "اختر العميل أولاً")); return; }
    try { const d = await post<{ id: number }>("/inbound-orders/manual", { customer_id: Number(cust), lines: [] }); nav(`/sales/inbound/${d.id}`); } catch (e: any) { setError(e.message); }
  };

  return (
    <div className="space-y-6">
      <SalesNav />
      <div className="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-4">
        <div>
          <h1 className="text-3xl font-bold">{T("Incoming orders", "الطلبيات الواردة")}</h1>
          <p className="text-muted-foreground mt-1">{T("Orders the client companies send by e-mail are read automatically, checked against our prices and margin, then reviewed and confirmed here.", "الطلبيات التي ترسلها الشركات بالبريد تُقرأ تلقائياً وتُقارن بأسعارنا ونسبة الربح، ثم تُراجع وتُؤكد هنا.")}</p>
        </div>
        {reviewer && (
          <div className="flex flex-wrap gap-2 items-center">
            <Button variant="outline" className="gap-2" disabled={busy} onClick={() => fetchMail()}><Mail className="h-4 w-4" />{T("Check mail", "فحص البريد")}</Button>
            <select aria-label="customer" className={`${selectClass} w-44`} value={cust} onChange={(e) => setCust(e.target.value)}><option value="">{T("Customer (optional)", "العميل (اختياري)")}</option>{customers.data?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>
            <input ref={file} type="file" accept="application/pdf" className="hidden" onChange={(e) => upload(e.target.files?.[0])} />
            <Button className="gap-2" disabled={busy} onClick={() => file.current?.click()}><Upload className="h-4 w-4" />{T("Upload PDF", "رفع PDF")}</Button>
            <Button variant="ghost" className="gap-2" onClick={manual}><Plus className="h-4 w-4" />{T("Type it", "إدخال يدوي")}</Button>
          </div>
        )}
      </div>
      <div className="flex gap-2 flex-wrap">
        {[["New", "To review", "للمراجعة"], ["Waiting", "Store to check", "بانتظار المخزن"], ["Confirmed", "Confirmed", "المؤكدة"], ["Rejected", "Not accepted", "المرفوضة"], ["", "All", "الكل"]].map(([k, en, ar]) => (
          <Button key={k} size="sm" variant={filter === k ? "default" : "outline"} onClick={() => setFilter(k)}>{T(en, ar)}</Button>
        ))}
      </div>
      <ErrorBox message={list.error || error} />
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Order", "الطلبية")}</TableHead><TableHead className={align}>{T("Customer", "العميل")}</TableHead><TableHead className={align}>{T("From", "المصدر")}</TableHead>
            <TableHead className={align}>{T("Deliver", "التسليم")}</TableHead><TableHead className={align}>{T("Lines", "البنود")}</TableHead><TableHead className={align}>{T("Status", "الحالة")}</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            {list.data?.map((r) => (
              <TableRow key={r.id} className="cursor-pointer" onClick={() => nav(`/sales/inbound/${r.id}`)}>
                <TableCell><Link to={`/sales/inbound/${r.id}`} className="font-mono text-primary underline">{r.number}</Link>{r.customer_ref && <span className="block text-xs text-muted-foreground" dir="ltr">{r.customer_ref}</span>}</TableCell>
                <TableCell>{r.customer_name ?? <span className="text-amber-700">{T("unknown", "غير محدد")}</span>}</TableCell>
                <TableCell className="text-sm">{isRTL ? SRC[r.source]?.[1] : SRC[r.source]?.[0]}{r.email_from && <span className="block text-xs text-muted-foreground truncate max-w-[200px]" dir="ltr">{r.email_from}</span>}</TableCell>
                <TableCell dir="ltr" className="text-sm">{r.delivery_date ?? "—"}</TableCell>
                <TableCell>{r.lines_count} · <span dir="ltr">{Math.round(r.total_kg).toLocaleString()} kg</span>{r.unmatched > 0 && <Badge className="ms-2 bg-amber-500 hover:bg-amber-500">{r.unmatched} {T("to match", "غير مطابق")}</Badge>}</TableCell>
                <TableCell className="space-x-1 space-x-reverse">
                  <Badge className={IO_STATUS[r.status]?.[2]}>{isRTL ? IO_STATUS[r.status]?.[1] : IO_STATUS[r.status]?.[0]}</Badge>
                  {r.store_status && <Badge className={IO_STATUS[r.store_status]?.[2]}>{isRTL ? IO_STATUS[r.store_status]?.[1] : IO_STATUS[r.store_status]?.[0]}</Badge>}
                </TableCell>
              </TableRow>
            ))}
            {list.data && list.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{T("Nothing here", "لا شيء هنا")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>
    </div>
  );
}
