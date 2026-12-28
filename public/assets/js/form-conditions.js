// Used by both the agent form and the isolated builder preview.
function evaluateFormItem(item, read) {
    const conditions = [...(item.conditions || [])];
    if (item.when_field) conditions.push({field:item.when_field, values:item.when_values});
    function matches(rules, mode) {
        const test = rule => {
            const value = (read(rule.field) || '').trim();
            if (rule.minimum !== undefined) return value !== '' && Number(value) >= rule.minimum;
            return rule.values?.length ? rule.values.includes(value) : Boolean(value);
        };
        return mode === 'any' ? rules.some(test) : rules.every(test);
    }
    return {
        visible: !conditions.length || matches(conditions, item.match),
        required: Boolean(item.required || (item.required_when?.length && matches(item.required_when, item.required_match))),
    };
}
