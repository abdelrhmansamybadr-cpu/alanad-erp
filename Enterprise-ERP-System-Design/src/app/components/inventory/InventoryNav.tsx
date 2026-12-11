import { ModuleTabs, type ModuleTab } from "../ui/ModuleTabs";

const TABS: ModuleTab[] = [
  ["/inventory", "Stock now", "المخزون الآن", true, true],
  ["/inventory/receiving", "Receiving at the gate", "الاستلام عند البوابة", false, true],
  ["/inventory/use-first", "Use first", "استخدم أولاً", false, true],
  ["/inventory/returns", "Returns to sellers", "المرتجعات للبائعين", false, true],
  ["/inventory/warehouses", "Cold rooms", "غرف التبريد", false, true],
  ["/inventory/products", "Items", "الأصناف", false],
  ["/inventory/sorting", "Sorting into grades", "الفرز إلى درجات", false],
  ["/inventory/adjustments", "Correct the stock", "تصحيح المخزون", false],
  ["/inventory/movements", "Stock movements", "حركة المخزون", false],
];

export function InventoryNav() {
  return <ModuleTabs tabs={TABS} label="inventory" />;
}
