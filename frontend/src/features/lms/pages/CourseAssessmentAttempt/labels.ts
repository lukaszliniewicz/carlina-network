import { _x } from '@/shared/i18n/wordpress';

export const questionTypeLabel = (type: string) => {
    switch (type) {
        case 'single_choice':
            return _x('single choice', 'assessment question type', 'iarf-network');
        case 'multiple_response':
            return _x('multiple response', 'assessment question type', 'iarf-network');
        case 'true_false':
            return _x('true false', 'assessment question type', 'iarf-network');
        case 'short_answer':
            return _x('short answer', 'assessment question type', 'iarf-network');
        case 'long_answer':
            return _x('long answer', 'assessment question type', 'iarf-network');
        case 'file_submission':
            return _x('file submission', 'assessment question type', 'iarf-network');
        default:
            return type.replaceAll('_', ' ');
    }
};

export const scanStatusLabel = (status: string) => {
    switch (status) {
        case 'pending':
            return _x('pending', 'uploaded file scan status', 'iarf-network');
        case 'clean':
            return _x('clean', 'uploaded file scan status', 'iarf-network');
        case 'infected':
            return _x('infected', 'uploaded file scan status', 'iarf-network');
        case 'rejected':
            return _x('rejected', 'uploaded file scan status', 'iarf-network');
        default:
            return status;
    }
};

export const assessmentTypeLabel = (type: string) => {
    switch (type) {
        case 'quiz':
            return _x('Quiz', 'assessment activity type', 'iarf-network');
        case 'test':
            return _x('Test', 'assessment activity type', 'iarf-network');
        case 'assignment':
            return _x('Assignment', 'assessment activity type', 'iarf-network');
        default:
            return type.replaceAll('_', ' ');
    }
};

export const attemptStatusLabel = (status: string) => {
    switch (status) {
        case 'in_progress':
            return _x('in progress', 'assessment attempt status', 'iarf-network');
        case 'submitted':
            return _x('submitted', 'assessment attempt status', 'iarf-network');
        case 'needs_grading':
            return _x('needs grading', 'assessment attempt status', 'iarf-network');
        case 'auto_graded':
            return _x('auto graded', 'assessment attempt status', 'iarf-network');
        case 'graded':
            return _x('graded', 'assessment attempt status', 'iarf-network');
        case 'returned':
            return _x('returned', 'assessment attempt status', 'iarf-network');
        case 'reopened':
            return _x('reopened', 'assessment attempt status', 'iarf-network');
        case 'voided':
            return _x('voided', 'assessment attempt status', 'iarf-network');
        default:
            return status.replaceAll('_', ' ');
    }
};
