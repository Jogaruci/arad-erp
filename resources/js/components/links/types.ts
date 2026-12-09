export interface LinkItem {
    uuid: string;
    title: string;
    url: string;
    host: string | null;
    section: string | null;
    show_url: boolean;
    new_tab: boolean;
    icon_mode: 'favicon' | 'custom' | 'none';
    is_published: boolean;
    version: number;
    icon: string | null;
    has_custom_icon: boolean;
    favicon_missing: boolean;
    is_global?: boolean;
    roles?: number[];
    departments?: number[];
}
