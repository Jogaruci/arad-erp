DROP TABLE IF EXISTS sal_quotation_lines, sal_quotations;
DELETE FROM doc_sequences WHERE code IN ('QT', 'PI');
