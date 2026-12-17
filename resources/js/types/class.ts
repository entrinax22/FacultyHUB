/** The class a page belongs to, shared by the server with every page. */
export type ClassSummary = {
    id: string;
    name: string;
    subject_code: string | null;
    subject_name: string | null;
    /** Which notebook cover colour this class uses (.cover-0 to .cover-7). */
    cover: number;
};

export type ClassArea =
    | 'overview'
    | 'modules'
    | 'assignments'
    | 'attendance'
    | 'class-record'
    | 'grades';

export type CurrentClass = ClassSummary & {
    term: string | null;
    area: ClassArea;
};
