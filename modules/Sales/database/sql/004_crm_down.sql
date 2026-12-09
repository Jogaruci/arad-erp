DROP TABLE IF EXISTS crm_share_hits, crm_share_documents, crm_shares, crm_document_items, crm_documents,
    crm_lead_orders, crm_activity_files, crm_activities, crm_lead_watchers, crm_lead_items, crm_leads,
    crm_lost_reasons, crm_sources, crm_stages;
DELETE FROM doc_sequences WHERE code = 'LD';
