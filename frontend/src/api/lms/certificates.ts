import client from '../client';

export interface CertificateArtwork {
    attachment_id: number;
    url: string;
    alt: string;
}

export interface CertificateTemplate {
    id: number;
    title: string;
    status: 'draft' | 'published' | 'retired';
    revision_number: number;
    template_html: string;
    template_styles: string;
    locale: string;
    issuer_snapshot: {
        name: string;
        website: string;
        recipient_display: 'full_name' | 'initials' | 'hidden';
        validity_days: number;
        logo?: CertificateArtwork;
        signature?: CertificateArtwork;
        signatory_name?: string;
    };
    checksum: string;
}

export interface CertificateAward {
    id: number;
    public_code: string;
    recipient_name_snapshot?: string;
    course_title_snapshot?: string;
    course_title?: string;
    credential_mode: 'attendance' | 'completion' | 'achievement';
    status: 'issued' | 'revoked' | 'expired';
    issued_at: string;
    expires_at?: string | null;
    replaces_award_uuid?: string | null;
}

export const getCertificateTemplates = (
    courseId: number,
): Promise<{
    templates: CertificateTemplate[];
    starter: Omit<CertificateTemplate, 'id' | 'status' | 'revision_number' | 'checksum'>;
}> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/certificate-templates`)
        .then((response) => response.data);
export const createCertificateTemplate = (
    courseId: number,
    payload: Record<string, unknown>,
): Promise<CertificateTemplate> =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/management/certificate-templates`, payload)
        .then((response) => response.data);
export const reviseCertificateTemplate = (
    courseId: number,
    templateId: number,
    payload: Record<string, unknown>,
): Promise<CertificateTemplate> =>
    client
        .patch(
            `iarf-lms/v1/courses/${courseId}/management/certificate-templates/${templateId}`,
            payload,
        )
        .then((response) => response.data);
export const publishCertificateTemplate = (
    courseId: number,
    templateId: number,
): Promise<CertificateTemplate> =>
    client
        .post(
            `iarf-lms/v1/courses/${courseId}/management/certificate-templates/${templateId}/publish`,
        )
        .then((response) => response.data);
export const getCertificateAwards = (
    courseId: number,
    params: Record<string, unknown> = {},
): Promise<{ awards: CertificateAward[] }> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/management/certificates`, { params })
        .then((response) => response.data);
export const issueCertificate = (
    courseId: number,
    payload: { user_id: number; override?: boolean; reason?: string },
): Promise<CertificateAward> =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/management/certificates`, payload)
        .then((response) => response.data);
export const revokeCertificate = (
    courseId: number,
    awardId: number,
    reason: string,
): Promise<CertificateAward> =>
    client
        .post(`iarf-lms/v1/courses/${courseId}/management/certificates/${awardId}/revoke`, {
            reason,
        })
        .then((response) => response.data);
export const getMyCertificates = (courseId: number): Promise<{ awards: CertificateAward[] }> =>
    client.get(`iarf-lms/v1/courses/${courseId}/my-certificates`).then((response) => response.data);
export const renderCertificate = (
    courseId: number,
    awardId: number,
): Promise<{ html: string; filename: string }> =>
    client
        .get(`iarf-lms/v1/courses/${courseId}/my-certificates/${awardId}/render`)
        .then((response) => response.data);
