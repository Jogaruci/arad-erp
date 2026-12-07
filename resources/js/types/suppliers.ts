/** Supplier of an inventory item with its catalogue number (order code). */
export interface SupplierLink {
    id: number;
    supplier_id: number;
    name: string;
    supplier_part_number: string | null;
    product_url: string | null;
    is_preferred: boolean;
    moq: string | null;
    lead_time_days: number | null;
    version: number;
    price: string | null;
    currency_code: string | null;
    price_date: string | null;
}
