// Printed RFQ / PO: ATTN of the recipient and "Ship to" with its ATTN (DocParties on the server).
export interface DocPartiesForm {
    attn_name: string;
    attn_phone: string;
    attn_email: string;
    ship_to: string;
    ship_attn_name: string;
    ship_attn_phone: string;
    ship_attn_email: string;
}
