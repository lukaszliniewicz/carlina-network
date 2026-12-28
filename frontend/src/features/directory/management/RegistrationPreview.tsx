import { useId, useState } from 'react';
import { Button } from '@/shared/components/ui';
import { registrationFieldState } from '../fields/registrationFieldState';
import type { CompiledRegistrationSchema, FieldValue } from '../fields/schema';
import RuleTestResults from './rules/RuleTestResults';
import RegistrationForm from '../registration/RegistrationForm';
import { __ } from '@/shared/i18n/wordpress';

export default function RegistrationPreview({ schema }: { schema: CompiledRegistrationSchema }) {
    const [answers, setAnswers] = useState<Record<string, FieldValue>>({});
    const formId = useId();
    const state = registrationFieldState(schema, answers);
    return (
        <>
            {Object.keys(answers).length > 0 && (
                <div className="flex justify-end px-4 pt-4">
                    <Button size="sm" onClick={() => setAnswers({})}>
                        {__('Clear test answers', 'iarf-network')}
                    </Button>
                </div>
            )}
            <RegistrationForm
                schema={schema}
                answers={answers}
                state={state}
                onChange={(id, value) => setAnswers((current) => ({ ...current, [id]: value }))}
                formId={formId}
                preview
            />
            <RuleTestResults schema={schema} state={state} />
        </>
    );
}
