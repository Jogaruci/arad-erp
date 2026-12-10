/** A category of Inventory for pickers: label "Section › Parent › Category", path = ids from the top ("4.7.12"). */
export interface CategoryOption {
    id: number;
    name: string;
    section: string;
    depth: number;
    path: string;
    label: string;
}
