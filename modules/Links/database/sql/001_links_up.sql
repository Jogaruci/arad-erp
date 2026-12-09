-- Links: quick links to often used web pages. Company links (owner_id NULL) are set by the admin for everyone,
-- for roles and / or departments; every user can add own links that only he / she sees (owner_id = the user).
CREATE TABLE lnk_links (
    id                 bigserial PRIMARY KEY,
    uuid               uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    owner_id           bigint      REFERENCES users (id) ON DELETE CASCADE,
    title              text        NOT NULL CHECK (btrim(title) <> ''),
    url                text        NOT NULL CHECK (url ~* '^https?://[^\s]+$'),
    host               text,
    section            text,
    sort               integer     NOT NULL DEFAULT 0,
    show_url           boolean     NOT NULL DEFAULT true,
    new_tab            boolean     NOT NULL DEFAULT true,
    icon_mode          text        NOT NULL DEFAULT 'favicon' CHECK (icon_mode IN ('favicon', 'custom', 'none')),
    favicon_file_id    bigint      REFERENCES files (id) ON DELETE SET NULL,
    favicon_checked_at timestamptz,
    icon_file_id       bigint      REFERENCES files (id) ON DELETE SET NULL,
    is_published       boolean     NOT NULL DEFAULT true,
    is_global          boolean     NOT NULL DEFAULT true,
    created_by         bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at         timestamptz NOT NULL DEFAULT now(),
    updated_at         timestamptz NOT NULL DEFAULT now(),
    version            integer     NOT NULL DEFAULT 1
);
CREATE INDEX lnk_links_owner_idx ON lnk_links (owner_id, sort);
CREATE INDEX lnk_links_host_idx ON lnk_links (host) WHERE favicon_file_id IS NOT NULL;

-- company links for chosen roles / departments (department = HR department, no foreign key: HR is a separate module)
CREATE TABLE lnk_link_roles (
    link_id bigint NOT NULL REFERENCES lnk_links (id) ON DELETE CASCADE,
    role_id bigint NOT NULL REFERENCES roles (id) ON DELETE CASCADE,
    PRIMARY KEY (link_id, role_id)
);
CREATE TABLE lnk_link_departments (
    link_id       bigint NOT NULL REFERENCES lnk_links (id) ON DELETE CASCADE,
    department_id bigint NOT NULL,
    PRIMARY KEY (link_id, department_id)
);

CREATE TRIGGER lnk_links_version BEFORE UPDATE ON lnk_links FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER lnk_links_audit   AFTER INSERT OR UPDATE OR DELETE ON lnk_links FOR EACH ROW EXECUTE FUNCTION erp_audit();
