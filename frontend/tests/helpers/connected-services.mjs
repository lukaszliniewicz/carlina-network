// The course settings of a site that has every service connected. Screens that add files, recordings and
// meetings read this answer first and offer only what is connected; without it they offer links alone.
export const connectedServices = {
    connections: { library: true, google_drive: true, zoom: true, youtube_upload: true },
};

export const isSettingsRead = (pathname) => pathname.endsWith('/iarf-lms/v1/settings');
