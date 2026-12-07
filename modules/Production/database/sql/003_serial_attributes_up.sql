-- Fast lookup of the data sent by Aster Data (IMEI, MAC, unique number) - search and duplicate check.
CREATE INDEX prd_serials_imei1_idx    ON prd_serials ((attributes ->> 'imei1'))         WHERE attributes ? 'imei1';
CREATE INDEX prd_serials_imei2_idx    ON prd_serials ((attributes ->> 'imei2'))         WHERE attributes ? 'imei2';
CREATE INDEX prd_serials_eth_mac1_idx ON prd_serials ((attributes ->> 'eth_mac1'))      WHERE attributes ? 'eth_mac1';
CREATE INDEX prd_serials_eth_mac2_idx ON prd_serials ((attributes ->> 'eth_mac2'))      WHERE attributes ? 'eth_mac2';
CREATE INDEX prd_serials_wifi_mac_idx ON prd_serials ((attributes ->> 'wifi_mac'))      WHERE attributes ? 'wifi_mac';
CREATE INDEX prd_serials_unique_idx   ON prd_serials ((attributes ->> 'unique_number')) WHERE attributes ? 'unique_number';
