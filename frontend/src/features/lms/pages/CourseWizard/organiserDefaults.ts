/**
 * The preset organiser row for a new or unset course, taken from the server. Without the Library
 * the server offers none, so the list stays empty and nothing refers to a Library author.
 */
export const defaultOrganiserRows = (
    summary: { library_author_id: number; name: string } | null | undefined,
) =>
    summary
        ? [
              {
                  library_author_id: summary.library_author_id,
                  role: 'organiser' as const,
                  name: summary.name,
                  display_name: '',
                  sort_order: 0,
                  grant_access: false,
                  receive_notifications: false,
              },
          ]
        : [];
