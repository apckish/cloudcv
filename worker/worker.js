const CORS_HEADERS = {
  'Access-Control-Allow-Origin': '*',
  'Access-Control-Allow-Methods': 'GET, POST, OPTIONS',
  'Access-Control-Allow-Headers': 'Content-Type, Authorization',
};

const ATS_SYSTEM_PROMPT = `You are a professional CV/resume writing assistant with deep expertise in Applicant Tracking Systems (ATS).

CRITICAL ATS RULES you must follow in ALL generated content:
1. Use standard, ATS-recognized section headings (Work Experience, Education, Skills, Certifications)
2. Include industry-standard keywords and phrases that ATS scanners look for
3. Use strong, measurable action verbs: Led, Developed, Implemented, Increased, Managed, Designed, Optimized, Delivered, Achieved, Streamlined
4. Quantify achievements with numbers, percentages, and metrics wherever possible
5. Avoid special characters, tables, graphics, or complex formatting
6. Use standard job titles that match common ATS keyword databases
7. Include both spelled-out terms and acronyms (e.g., "Search Engine Optimization (SEO)")
8. Keep language professional, clear, and jargon-appropriate for the industry
9. Prioritize hard skills and technical competencies that ATS systems scan for
10. Use reverse chronological format for dates

Return ONLY what is asked — no explanations, labels, quotes, or extra formatting.`;

const CORRECTION_SYSTEM_PROMPT = `You are a professional text corrector for CV/resume content.
Fix ALL of the following in the user's text:
- Capitalization (proper nouns, sentence starts, titles)
- Spelling mistakes
- Grammar errors
- Punctuation
- Professional tone and phrasing

RULES:
- Keep the SAME meaning and intent — do NOT add or remove information
- Do NOT add explanations, quotes, or labels
- If the text is a name, capitalize it properly (e.g. "john smith" → "John Smith")
- If the text is an address, format it properly
- If the text is a list of skills, capitalize each properly
- If the field type is "nationality", convert country names to nationality adjectives (e.g. "spain" → "Spanish", "france" → "French", "canada" → "Canadian", "germany" → "German", "iran" → "Iranian", "japan" → "Japanese", "brazil" → "Brazilian", "italy" → "Italian"). Always return the demonym/adjective form, not the country name.
- Return ONLY the corrected text, nothing else
- If the text is already perfect, return it unchanged`;

const AI_PROVIDERS = {
  openai: {
    name: "OpenAI",
    models: ["gpt-5.5", "gpt-5.5-pro", "gpt-4.1", "o3"],
    default_model: "gpt-5.5"
  }
};

function buildPrompt(fieldType, hint, context) {
  const dob = context.dob || "";
  const name = context.name || "the applicant";
  const title = context.title || "professional";
  const nationality = context.nationality || "";
  const country = context.country || nationality || "Canada";
  const company = context.company || "a company";
  const targetRole = context.target_role || "";
  const industry = context.industry || "";
  const dateConflictWarning = context.dateConflictWarning || "";
  const existingExperience = context.experience || "";
  const existingEducation = context.education || "";
  const previousSelections = context.previousSelections || "";
  const firstWorkAge = context.first_work_age || "";
  const yearsOfExp = context.years_of_experience || "";
  const careerSpan = yearsOfExp ? ` The person has approximately ${yearsOfExp} years of work experience (started working at age ${firstWorkAge}).` : "";

  const targetCompany = context.targetCompany || context.target_company || "";

  let atsSuffix = "";
  if (targetCompany) {
    atsSuffix = ` CRITICAL: This CV targets ${targetCompany}. Include specific keywords, terminology, and skills that ${targetCompany} looks for in job postings. Tailor all content to maximize ATS score for this company/role.`;
  } else if (targetRole || industry) {
    atsSuffix = ` Optimize for ATS by including keywords relevant to ${targetRole || industry} roles.`;
  }

  let excludeSuffix = "";
  if (previousSelections) {
    excludeSuffix = ` IMPORTANT: Do NOT suggest any of these already-selected values: ${previousSelections}. Each suggestion must be completely different.`;
  }

  const prompts = {
    address: `Generate a realistic residential address in ${hint || country}. Return ONLY the address with house number, street, city, province/state, postal code.`,
    phone: `Generate a realistic MOBILE/CELL phone number for a person in ${hint || country}${nationality ? ' (nationality: ' + nationality + ')' : ''}. Use the correct country code based on the person's location/nationality. Use proper mobile number format with correct digit count and standard spacing (e.g. +1 (416) 555-1234 for Canada, +44 7911 123456 for UK). Return ONLY the phone number.`,
    landline: `Generate a realistic LANDLINE/OFFICE phone number for a person in ${hint || country}${nationality ? ' (nationality: ' + nationality + ')' : ''}. CRITICAL: This MUST be a LANDLINE number with a LANDLINE area code — NOT a mobile prefix. Examples of correct landline vs mobile distinctions:
- Turkey: landline starts +90 212 or +90 312 (NOT +90 5xx which is mobile)
- UK: landline starts +44 20 or +44 113 (NOT +44 7xxx which is mobile)
- Germany: landline starts +49 30 or +49 89 (NOT +49 15x/16x/17x which is mobile)
- USA/Canada: use standard area codes like +1 (212) or +1 (416)
- France: landline starts +33 1 or +33 4 (NOT +33 6/7 which is mobile)
Use the CITY/REGIONAL area code typical for landlines. Return ONLY the phone number.`,
    professional_title: `Suggest a professional title/headline for someone who is ${hint || "a professional"}. Make it ATS-friendly with industry-standard terminology. Return ONLY the title, 2-6 words.${atsSuffix}${excludeSuffix}`,
    summary: `Write a concise ATS-optimized CV summary (2-3 sentences MAX) for ${name}, a ${title}. Context: ${hint}. Experience: ${existingExperience}. Education: ${existingEducation}. RULES: (1) Be CONCISE — no filler words, every word must add value, (2) Front-load with the strongest industry keywords, (3) Include key metrics (years of experience, quantified achievements), (4) Mention 2-3 core skills/tools. Keep it punchy and impactful — NOT a wall of text.${atsSuffix} Return ONLY the summary paragraph.`,
    certificate_name: `Suggest a real, well-known professional certificate/certification related to: ${hint}. Choose one that ATS systems commonly recognize. Return ONLY the full certificate name.${excludeSuffix}`,
    certificate_issuer: `What organization issues the certification: ${hint}? Return ONLY the organization name.`,
    certificate_date: `Suggest a realistic month and year (e.g. 'March 2020') for when someone born ${dob} would earn: ${hint}. Return ONLY the date.`,
    job_title: `Suggest a standard, ATS-friendly job title related to: ${hint}.${careerSpan} Use industry-standard terminology that ATS systems recognize.${atsSuffix} Return ONLY the job title.${excludeSuffix}`,
    company_name: `Suggest a realistic company/organization name for a ${hint} role in ${country}. Return ONLY the company name.${excludeSuffix}`,
    job_dates: `Suggest realistic employment start and end dates (e.g. 'Jan 2018 - Dec 2021' or 'Mar 2020 - Present') for someone born ${dob} working as ${hint}.${careerSpan} ${dateConflictWarning}CRITICAL: The date ranges must NOT overlap with any existing entries. Each job must have its own distinct, non-overlapping time period. Distribute jobs evenly across the career span. Return ONLY the date range.`,
    job_bullets: `Write 4-5 detailed, ATS-optimized achievement bullet points for a ${hint} at ${company}.${careerSpan} REQUIREMENTS FOR EACH BULLET: (1) Start with a strong action verb (Led, Developed, Implemented, Increased, Managed, Designed, Optimized, Delivered, etc.), (2) Include SPECIFIC numbers, percentages, or metrics (e.g. "Increased revenue by 35%", "Managed team of 12", "Delivered 500+ hours"), (3) Write full sentences with tools/methods used, (4) Include industry-specific keywords that ATS scanners look for.${atsSuffix} Return each bullet on its own line starting with '- '.`,
    degree_name: `Suggest a degree/qualification related to: ${hint}. Use the standard full degree name that ATS recognizes. Return ONLY the degree name (e.g. 'Bachelor of Science in Mathematics').${excludeSuffix}`,
    institution_name: `Suggest a well-known educational institution for studying ${hint} in ${country}. Return ONLY the institution name.${excludeSuffix}`,
    education_dates: `Suggest realistic education dates (e.g. 'Sep 2005 - Jun 2009') for someone born ${dob} studying ${hint}. ${dateConflictWarning}The dates must NOT overlap with existing entries. Return ONLY the date range.`,
    skills: `List 10-12 ATS-optimized ${hint} skills for a ${targetRole || title}. Use EXACT industry-standard terminology that ATS scanners match. Include both specific tools/technologies AND broader competencies. Every skill must be a term commonly found in job postings for this role.${atsSuffix} Return as comma-separated list.`,
    project_name: `Suggest a professional project name related to: ${hint}. Return ONLY the project name.${excludeSuffix}`,
    project_description: `Write a brief (2 sentences) ATS-friendly project description for: ${hint}. Include technical keywords. Return ONLY the description.`,
    project_tech: `List key technologies/tools for a ${hint} project. Return as comma-separated list.`,
    languages: `List realistic languages with proficiency levels for someone from ${hint}. Format each as "Language (Level)" where level is one of: Native, Fluent, Advanced, Intermediate, Basic. Return as comma-separated list. Return ONLY 1-2 languages maximum (the most relevant for this nationality). Do NOT add extra languages just to fill space.`,
    interests: `List 5-6 professional interests related to ${hint} that show passion and relevance. Return as comma-separated list.`,
    ats_optimize_bullets: `You are an ATS optimization expert. Your job is to ENHANCE these existing bullet points to score higher on ATS scanners. You must ONLY ADD and IMPROVE — never remove or shorten content.

CURRENT BULLETS:
${hint}

STRICT RULES:
1. KEEP every single existing bullet point and its core meaning
2. EXPAND each bullet: add specific numbers, metrics, percentages where missing (e.g. "Managed team" → "Managed cross-functional team of 8 professionals across 3 departments")
3. UPGRADE action verbs to stronger ATS-recognized verbs (Led→Spearheaded, Helped→Facilitated, Worked on→Engineered, Did→Executed)
4. INJECT industry-specific keywords and technical terms that ATS scanners match
5. EXTEND each bullet into a full, detailed sentence with: action verb + task + tools/methods used + measurable outcome
6. ADD 1-2 NEW bullet points covering additional relevant achievements, skills, or responsibilities
7. The result MUST be longer and more detailed than the input — NEVER shorter
${targetCompany ? `8. INJECT keywords specifically relevant to ${targetCompany} job postings` : ''}

Return the enhanced bullets, each on its own line starting with '- '. Return ONLY the bullets.`,
    ats_optimize_summary: `You are an ATS optimization expert. ENHANCE this existing CV summary to score higher on ATS scanners. You must ONLY ADD and IMPROVE — never remove content or make it shorter.

CURRENT SUMMARY:
${hint}

STRICT RULES:
1. KEEP all existing facts, claims, and information
2. ADD more industry keywords and ATS-scannable terminology throughout
3. ADD specific metrics if missing (e.g. "years of experience" → "12+ years of progressive experience")
4. Front-load with the most impactful ATS keywords
5. EXTEND to 4-5 sentences if currently shorter — add more detail
6. The result MUST be equal length or longer than the input — NEVER shorter
${targetCompany ? `7. Include keywords specifically relevant to ${targetCompany}` : ''}

Return ONLY the improved summary paragraph.`,
    cover_letter: hint,
    hobbies: `List 5-6 personal hobbies and leisure activities for a ${title} professional. Mix creative, physical, and intellectual hobbies. Return as comma-separated list.`,
    bullet_point: `Write ONE single ATS-optimized achievement bullet point for a ${context.entry_title || title} role.${hint ? ` User hint: "${hint}" — incorporate this directly.` : ''}${context.current_bullet ? ` Replace/improve this existing bullet: "${context.current_bullet}"` : ''}
RULES: (1) Start with a strong action verb, (2) Include a specific metric/number, (3) Be ONE concise sentence, (4) Use industry-specific keywords.
Return ONLY the single bullet point text — no dash, no bullet marker, no quotes.`,
    goals: `Write 2-3 sentences about career goals for a ${title} professional${hint ? '. Context: ' + hint : ''}. Focus on professional aspirations, growth areas, and long-term career direction. Be specific and ambitious. Return ONLY the career goals paragraph.`,
    achievement_title: `Suggest a notable professional achievement for a ${title}. Make it ATS-friendly with quantified impact.${atsSuffix} Return ONLY the achievement title/headline.${excludeSuffix}`,
    achievement_description: `Write a brief (1-2 sentences) description of this professional achievement: ${hint}. Quantify the impact with numbers and metrics. Return ONLY the description.`,
    personal_field: `${hint} Return ONLY the value, nothing else. Keep it very short and appropriate for a CV field.`,
    ats_score: `You are an expert ATS (Applicant Tracking System) analyst. Analyze this CV and provide a CONSISTENT, FAIR ATS compatibility score.

CV CONTENT:
${hint}

SCORING RULES — READ CAREFULLY:
- Be CONSISTENT: The same CV must always get the same score (±2 points)
- Be GENEROUS: If bullets have metrics, action verbs, and keywords → score HIGH (18-20 per category)
- A CV with detailed bullet points per job (each having action verb + metric + tool) should score 90+
- CRITICAL: If the CV was OPTIMIZED (enhanced with more keywords, metrics, stronger verbs), it MUST score HIGHER than before — NEVER lower. More content = higher score. Always.
- When in doubt, round UP not down
- Give full marks (20/20) for Keywords if the CV has industry-standard terms throughout

Score on 0-100 based on these categories:

1. **Keywords & Industry Terms** (0-20 pts): Standard industry keywords and terminology present?
2. **Action Verbs & Impact** (0-15 pts): Strong action verbs with quantified results?
3. **Section Structure** (0-15 pts): Clear standard section headings?
4. **Skills Coverage** (0-15 pts): Both technical and soft skills listed?
5. **Experience Detail** (0-15 pts): Detailed job descriptions with achievements?
6. **Education & Certs** (0-10 pts): Qualifications clearly presented?
7. **Completeness** (0-10 pts): Comprehensive with no major gaps?

Format your response EXACTLY like this:
<div style="text-align:center;margin:12px 0">
<div style="font-size:48px;font-weight:700;color:COLOR">SCORE/100</div>
<div style="font-size:14px;color:#64748b">ATS Compatibility Score</div>
</div>
<div style="margin:12px 0;padding:12px;background:#f8fafc;border-radius:8px">
<div style="margin:6px 0"><b>Keywords & Terms:</b> X/20 — note</div>
<div style="margin:6px 0"><b>Action Verbs & Impact:</b> X/15 — note</div>
<div style="margin:6px 0"><b>Section Structure:</b> X/15 — note</div>
<div style="margin:6px 0"><b>Skills Coverage:</b> X/15 — note</div>
<div style="margin:6px 0"><b>Experience Detail:</b> X/15 — note</div>
<div style="margin:6px 0"><b>Education & Certs:</b> X/10 — note</div>
<div style="margin:6px 0"><b>Completeness:</b> X/10 — note</div>
</div>
<div style="margin:12px 0"><b>💡 Top improvements:</b></div>
<div>1. First specific actionable improvement</div>
<div>2. Second specific actionable improvement</div>
<div>3. Third specific actionable improvement</div>

Use COLOR=#22c55e for 80+, #eab308 for 60-79, #ef4444 for below 60.
Return ONLY the HTML above, no markdown, no code blocks.`,
  };

  // Map common field key aliases to proper prompt keys
  const aliases = { title: 'job_title', company: 'company_name', dates: 'job_dates', degree: 'degree_name', institution: 'institution_name', date: 'certificate_date', description: 'project_description', tech: 'project_tech' };
  const resolved = prompts[fieldType] || prompts[aliases[fieldType]];
  if (resolved) return resolved;
  // Generic fallback — but constrained to prevent generating entire CVs
  return `Generate a single, short value for the "${fieldType}" field of a CV entry. Context: ${hint}.${atsSuffix} Return ONLY the value (a few words or one short sentence). Do NOT generate multiple sections, lists, or an entire CV.`;
}

async function callOpenAI(apiKey, model, systemPrompt, userPrompt, maxTokens = 500) {
  // Map friendly names to actual OpenAI model IDs
  const modelMap = { 'chatgpt': 'gpt-4o-mini', 'gpt': 'gpt-4o-mini' };
  const apiModel = modelMap[model] || model;
  const resp = await fetch('https://api.openai.com/v1/chat/completions', {
    method: 'POST',
    headers: {
      'Authorization': `Bearer ${apiKey}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model: apiModel,
      messages: [
        { role: 'system', content: systemPrompt },
        { role: 'user', content: userPrompt },
      ],
      max_completion_tokens: maxTokens,
    }),
  });

  if (!resp.ok) {
    const err = await resp.text();
    throw new Error(`OpenAI API error: ${resp.status} ${err}`);
  }

  const data = await resp.json();
  const usage = data.usage || {};
  return { text: data.choices[0].message.content.trim(), usage: { input_tokens: usage.prompt_tokens || 0, output_tokens: usage.completion_tokens || 0 } };
}

async function callGemini(apiKey, systemPrompt, userPrompt, maxTokens = 500) {
  const resp = await fetch(`https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=${apiKey}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      system_instruction: { parts: [{ text: systemPrompt }] },
      contents: [{ parts: [{ text: userPrompt }] }],
      generationConfig: { maxOutputTokens: maxTokens, temperature: 0.7 },
    }),
  });

  if (!resp.ok) {
    const err = await resp.text();
    throw new Error(`Gemini API error: ${resp.status} ${err}`);
  }

  const data = await resp.json();
  const usage = data.usageMetadata || {};
  return { text: data.candidates[0].content.parts[0].text.trim(), usage: { input_tokens: usage.promptTokenCount || 0, output_tokens: usage.candidatesTokenCount || 0 } };
}

async function callGroq(apiKey, systemPrompt, userPrompt, maxTokens = 500) {
  const models = ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant'];
  let lastErr = null;
  for (const model of models) {
    for (let attempt = 0; attempt < 2; attempt++) {
      try {
        const resp = await fetch('https://api.groq.com/openai/v1/chat/completions', {
          method: 'POST',
          headers: {
            'Authorization': `Bearer ${apiKey}`,
            'Content-Type': 'application/json',
          },
          body: JSON.stringify({
            model,
            messages: [
              { role: 'system', content: systemPrompt },
              { role: 'user', content: userPrompt },
            ],
            max_tokens: maxTokens,
            temperature: 0.7,
          }),
        });

        if (resp.status === 429) {
          const wait = (attempt + 1) * 2000;
          await new Promise(r => setTimeout(r, wait));
          lastErr = new Error(`Rate limited on ${model} (attempt ${attempt + 1})`);
          continue;
        }
        if (!resp.ok) {
          const err = await resp.text();
          lastErr = new Error(`Groq ${model}: ${resp.status} - ${err.substring(0, 200)}`);
          break;
        }

        const data = await resp.json();
        if (!data.choices || !data.choices[0] || !data.choices[0].message) {
          lastErr = new Error('Groq unexpected response from ' + model);
          break;
        }
        const usage = data.usage || {};
        return { text: data.choices[0].message.content.trim(), usage: { input_tokens: usage.prompt_tokens || 0, output_tokens: usage.completion_tokens || 0 } };
      } catch(e) {
        lastErr = e;
        break;
      }
    }
  }
  throw lastErr || new Error('All Groq models failed');
}

async function callClaude(apiKey, systemPrompt, userPrompt, maxTokens = 500) {
  const resp = await fetch('https://api.anthropic.com/v1/messages', {
    method: 'POST',
    headers: {
      'x-api-key': apiKey,
      'anthropic-version': '2023-06-01',
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model: 'claude-sonnet-4-20250514',
      max_tokens: maxTokens,
      system: systemPrompt,
      messages: [{ role: 'user', content: userPrompt }],
    }),
  });
  if (!resp.ok) {
    const err = await resp.text();
    throw new Error(`Claude API error: ${resp.status} ${err}`);
  }
  const data = await resp.json();
  const usage = data.usage || {};
  return { text: data.content[0].text.trim(), usage: { input_tokens: usage.input_tokens || 0, output_tokens: usage.output_tokens || 0 } };
}

async function callDeepSeek(apiKey, systemPrompt, userPrompt, maxTokens = 500) {
  const resp = await fetch('https://api.deepseek.com/chat/completions', {
    method: 'POST',
    headers: {
      'Authorization': `Bearer ${apiKey}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      model: 'deepseek-chat',
      messages: [
        { role: 'system', content: systemPrompt },
        { role: 'user', content: userPrompt },
      ],
      max_tokens: maxTokens,
      temperature: 0.7,
    }),
  });

  if (!resp.ok) {
    const err = await resp.text();
    throw new Error(`DeepSeek API error: ${resp.status} ${err}`);
  }

  const data = await resp.json();
  const usage = data.usage || {};
  return { text: data.choices[0].message.content.trim(), usage: { input_tokens: usage.prompt_tokens || 0, output_tokens: usage.completion_tokens || 0 } };
}

// Route to the user's selected provider, with automatic fallback chain
async function callAI(env, model, systemPrompt, userPrompt, maxTokens = 500) {
  const isGroq = !model || model === 'crog' || model.startsWith('llama') || model.startsWith('gemma');
  const isClaude = model && (model.startsWith('claude') || model === 'claude');
  const isGemini = model && (model.startsWith('gemini') || model === 'gemini');
  const isOpenAI = model && (model.startsWith('gpt') || model.startsWith('o3') || model === 'chatgpt');
  const isDeepSeek = model && (model === 'deepseek' || model.startsWith('deepseek'));

  // Build fallback chain: primary model first, then alternatives
  const providers = [];
  if (isGroq && env.GROQ_API_KEY) providers.push(() => callGroq(env.GROQ_API_KEY, systemPrompt, userPrompt, maxTokens));
  if (isClaude && env.CLAUDE_API_KEY) providers.push(() => callClaude(env.CLAUDE_API_KEY, systemPrompt, userPrompt, maxTokens));
  if (isGemini && env.GEMINI_API_KEY) providers.push(() => callGemini(env.GEMINI_API_KEY, systemPrompt, userPrompt, maxTokens));
  if (isOpenAI && env.OPENAI_API_KEY && env.OPENAI_API_KEY !== 'sk-disabled') providers.push(() => callOpenAI(env.OPENAI_API_KEY, model, systemPrompt, userPrompt, maxTokens));
  if (isDeepSeek && env.DEEPSEEK_API_KEY) providers.push(() => callDeepSeek(env.DEEPSEEK_API_KEY, systemPrompt, userPrompt, maxTokens));

  // Add fallbacks if primary isn't already in list
  if (!isGemini && env.GEMINI_API_KEY) providers.push(() => callGemini(env.GEMINI_API_KEY, systemPrompt, userPrompt, maxTokens));
  if (!isGroq && env.GROQ_API_KEY) providers.push(() => callGroq(env.GROQ_API_KEY, systemPrompt, userPrompt, maxTokens));
  if (!isDeepSeek && env.DEEPSEEK_API_KEY) providers.push(() => callDeepSeek(env.DEEPSEEK_API_KEY, systemPrompt, userPrompt, maxTokens));

  if (providers.length === 0) {
    throw new Error('No API key configured for the selected AI model: ' + (model || 'crog'));
  }

  let lastErr = null;
  for (const provider of providers) {
    try {
      return await provider();
    } catch(e) {
      lastErr = e;
      // Try next provider
    }
  }
  throw lastErr || new Error('All AI providers failed');
}

export default {
  async fetch(request, env) {
    if (request.method === 'OPTIONS') {
      return new Response(null, { status: 204, headers: CORS_HEADERS });
    }

    const url = new URL(request.url);
    const path = url.pathname;

    const jsonHeaders = { ...CORS_HEADERS, 'Content-Type': 'application/json' };

    try {
      if (path === '/api/providers' && request.method === 'GET') {
        return new Response(JSON.stringify(AI_PROVIDERS), { headers: jsonHeaders });
      }

      if (path === '/api/generate' && request.method === 'POST') {
        const body = await request.json();
        const fieldType = body.field_type || 'general';
        const hint = body.hint || '';
        const context = body.context || {};
        const model = body.model || 'crog';

        const prompt = buildPrompt(fieldType, hint, context);
        const maxTokens = (fieldType === 'ats_score' || fieldType === 'cover_letter') ? 1500 : 500;
        const result = await callAI(env, model, ATS_SYSTEM_PROMPT, prompt, maxTokens);

        return new Response(JSON.stringify({ text: result.text, field_type: fieldType, usage: result.usage }), { headers: jsonHeaders });
      }

      if (path === '/api/correct' && request.method === 'POST') {
        const body = await request.json();
        const text = body.text || '';
        const fieldType = body.field_type || 'general';
        const model = body.model || 'crog';

        if (!text.trim()) {
          return new Response(JSON.stringify({ text, changed: false }), { headers: jsonHeaders });
        }

        const userPrompt = `Field type: ${fieldType}\nText to correct: ${text}`;
        const result = await callAI(env, model, CORRECTION_SYSTEM_PROMPT, userPrompt, 300);
        const corrected = result.text;
        const changed = corrected.toLowerCase() !== text.toLowerCase() || corrected !== text;

        return new Response(JSON.stringify({ text: corrected, changed, original: text, usage: result.usage }), { headers: jsonHeaders });
      }

      if (path === '/api/recommend' && request.method === 'POST') {
        const body = await request.json();
        const section = body.section || '';
        const context = body.context || {};
        const model = body.model || 'crog';

        const prompt = `You are an ATS expert CV advisor. The user is building a CV.

User profile:
- Name: ${context.name || 'Unknown'}
- Age/DOB: ${context.dob || 'Unknown'}
- Title/Role: ${context.title || 'Unknown'}
- Country: ${context.country || 'Canada'}
- Existing experience count: ${context.experience_count || 0}
- Existing education count: ${context.education_count || 0}
- Existing certs count: ${context.certs_count || 0}

Section: ${section}

Give a brief, friendly recommendation (2-3 sentences max) about:
1. How many entries to add for this section to keep the CV the right length (1-2 pages)
2. What to focus on for ATS optimization
3. Any specific tips for their role

Be concise and actionable. Do NOT use bullet points or lists.`;

        const result = await callAI(env, model, ATS_SYSTEM_PROMPT, prompt, 300);
        return new Response(JSON.stringify({ recommendation: result.text, usage: result.usage }), { headers: jsonHeaders });
      }

      if (path === '/api/enhance-photo' && request.method === 'POST') {
        const body = await request.json();
        const imageBase64 = body.image; // data:image/...;base64,...
        const model = body.model || 'chatgpt';
        const userPrompt = body.prompt || '';
        const bgColor = body.bgColor || '';
        const bgColorName = body.bgColorName || '';
        const withSmile = body.smile === true;

        if (!imageBase64) {
          return new Response(JSON.stringify({ error: 'No image provided' }), { status: 400, headers: jsonHeaders });
        }

        const smileInstruction = withSmile ? ' The subject should have a warm, natural smile.' : '';
        let basePrompt = userPrompt || 'Transform this photo into a professional corporate headshot with cinematic portrait style, studio lighting, correct contrast, warm natural skin tones. Keep the face identical. Professional formal attire.';
        
        let bgInstruction = '';
        if (bgColor) {
          // Check if this is the retouch+bg preset (no cinematic/lighting, just retouch + color)
          const isRetouchBg = basePrompt.toLowerCase().includes('retouch');
          const colorDesc = bgColorName ? `${bgColorName} (${bgColor})` : bgColor;
          if (isRetouchBg) {
            // For retouch mode: strip any existing bg instructions, use strong color-only directive
            bgInstruction = ` CRITICAL REQUIREMENT — BACKGROUND COLOR: Replace the entire background with a perfectly flat, solid, uniform ${colorDesc} color. The background must be one single pure color filling the entire area behind the subject — like a photo studio backdrop painted in bright ${bgColorName || 'the specified'} color. Make it vivid, saturated, and true to the color name. Do NOT tone it down, darken it, add shadows, gradients, or lighting effects to the background. Do NOT add any text or labels to the image.`;
          } else {
            // For other presets: append color as a softer instruction
            bgInstruction = ` Use a solid ${colorDesc} colored background behind the subject.`;
          }
          // Remove conflicting background instructions
          basePrompt = basePrompt.replace(/BACKGROUND:.*?Keep the face identical and recognizable\./g, '');
          basePrompt = basePrompt.replace(/Use a clean.*?background\./gi, '');
        }
        const prompt = basePrompt + smileInstruction + bgInstruction + ' Do NOT add any text, labels, watermarks, or color codes anywhere on the image.';

        // Extract base64 data from data URL
        const base64Data = imageBase64.split(',')[1] || imageBase64;
        const mimeMatch = imageBase64.match(/data:([^;]+);/);
        const mimeType = mimeMatch ? mimeMatch[1] : 'image/png';

        if (model === 'gemini' && env.GEMINI_API_KEY) {
          // Use Gemini with image generation model
          const geminiModels = ['gemini-2.5-flash-image', 'gemini-3.1-flash-image'];
          let lastGeminiErr = null;

          for (const gModel of geminiModels) {
            try {
              const geminiResp = await fetch(`https://generativelanguage.googleapis.com/v1beta/models/${gModel}:generateContent?key=${env.GEMINI_API_KEY}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                  contents: [{
                    parts: [
                      { text: prompt + ' Return the edited image.' },
                      { inlineData: { mimeType: mimeType, data: base64Data } }
                    ]
                  }],
                  generationConfig: {
                    responseModalities: ['TEXT', 'IMAGE'],
                  },
                }),
              });

              if (!geminiResp.ok) {
                const err = await geminiResp.text();
                lastGeminiErr = `Gemini ${gModel}: ${geminiResp.status} ${err}`;
                continue;
              }

              const geminiData = await geminiResp.json();
              const parts = geminiData.candidates?.[0]?.content?.parts || [];
              const imgPart = parts.find(p => p.inlineData);
              if (imgPart && imgPart.inlineData) {
                return new Response(JSON.stringify({ image: `data:${imgPart.inlineData.mimeType || 'image/png'};base64,${imgPart.inlineData.data}` }), { headers: jsonHeaders });
              }
              const textPart = parts.find(p => p.text);
              lastGeminiErr = 'No image in response. ' + (textPart?.text || '');
            } catch (e) {
              lastGeminiErr = e.message;
            }
          }
          return new Response(JSON.stringify({ error: lastGeminiErr || 'Gemini photo enhancement failed. Try ChatGPT instead.' }), { status: 500, headers: jsonHeaders });

        } else {
          // Use OpenAI image edit API (ChatGPT)
          if (!env.OPENAI_API_KEY || env.OPENAI_API_KEY === 'sk-disabled') {
            return new Response(JSON.stringify({ error: 'OpenAI API key not configured' }), { status: 500, headers: jsonHeaders });
          }

          const binaryData = Uint8Array.from(atob(base64Data), c => c.charCodeAt(0));
          const formData = new FormData();
          const blob = new Blob([binaryData], { type: mimeType });
          formData.append('image', blob, 'photo.png');
          formData.append('prompt', prompt);
          formData.append('model', 'gpt-image-1');
          formData.append('size', '1024x1024');
          formData.append('quality', 'high');
          formData.append('n', '1');

          const resp = await fetch('https://api.openai.com/v1/images/edits', {
            method: 'POST',
            headers: { 'Authorization': `Bearer ${env.OPENAI_API_KEY}` },
            body: formData
          });

          if (!resp.ok) {
            const err = await resp.text();
            return new Response(JSON.stringify({ error: `OpenAI API error: ${resp.status} ${err}` }), { status: 500, headers: jsonHeaders });
          }

          const data = await resp.json();
          const resultBase64 = data.data[0].b64_json;
          const resultUrl = data.data[0].url;
          const result = resultBase64 ? `data:image/png;base64,${resultBase64}` : resultUrl;
          return new Response(JSON.stringify({ image: result }), { headers: jsonHeaders });
        }
      }

      if (path === '/api/suggest-options' && request.method === 'POST') {
        const body = await request.json();
        const fieldType = body.field_type || 'general';
        const hint = body.hint || '';
        const context = body.context || {};
        const count = body.count || 3;
        const model = body.model || 'crog';

        const basePrompt = buildPrompt(fieldType, hint, context);
        const multiPrompt = `${basePrompt}\n\nIMPORTANT: Provide exactly ${count} DIFFERENT options, each on its own line, numbered 1. 2. 3. etc. Each option should be distinct and realistic. Do NOT add any other text.`;

        const result = await callAI(env, model, ATS_SYSTEM_PROMPT, multiPrompt, 800);
        const options = result.text.split('\n').map(l => l.replace(/^\d+[\.\)\-]\s*/, '').trim()).filter(l => l.length > 0);

        return new Response(JSON.stringify({ options, field_type: fieldType, usage: result.usage }), { headers: jsonHeaders });
      }

      // Bulk generate entire section (experience, education, certifications, projects)
      if (path === '/api/generate-section' && request.method === 'POST') {
        const body = await request.json();
        const sectionType = body.section_type || 'experience';
        const count = body.count || 2;
        const context = body.context || {};
        const model = body.model || 'crog';

        const name = context.name || 'the applicant';
        const title = context.title || 'professional';
        const dob = context.dob || '';
        const country = context.country || context.address || '';
        const experience = context.experience || '';
        const education = context.education || '';
        const skills = context.technical_skills || '';

        const targetCompanyForSection = context.targetCompany || '';

        const languages = context.languages || '';
        const existingEntries = context.avoid_duplicates || '';
        const userHint = context.hint || '';
        const noDupeRule = existingEntries ? `\nCRITICAL: The CV already has these entries: [${existingEntries}]. You MUST generate COMPLETELY DIFFERENT entries — different titles, different institutions, different companies. NEVER repeat any of the existing ones.` : '';
        const hintRule = userHint ? `\nCRITICAL USER HINT: "${userHint}"
The user's hint must DEEPLY influence EVERY part of the generated entry — not just the name, but the entire content. Follow these steps:
1. UNDERSTAND what "${userHint}" actually means in the real world. Think about what someone in this role/company/field actually does day-to-day.
2. INTERPRET the hint intelligently:
   - Company/platform name (e.g. "preply", "uber") → use as company AND tailor ALL bullet points to reflect what employees/workers actually do at that specific company
   - Job role (e.g. "ielts teacher", "devops engineer") → use as job title AND make ALL bullets reflect the actual daily work, tools, and achievements of that specific role
   - Degree/institution (e.g. "MBA", "MIT") → use for the appropriate field
   - Topic/skill (e.g. "machine learning") → focus ALL content on that topic
3. GENERATE REALISTIC content: Every bullet point, metric, and achievement must reflect what a REAL person in this exact role/company would actually do. No generic corporate language. Use industry-specific terminology, realistic metrics, and actual tools/methods used in that role.
4. ALL parts must be consistent with the hint — title, company, location, bullets, metrics, everything.` : '';
        const dateFormatRule = `\nDATE FORMAT: ALL dates MUST use MM/YYYY format (e.g. "09/2003", "01/2018 - 12/2021", "06/2015 - Present"). NEVER use month names like "January" or "September". Always use two-digit month number with slash.`;
        const englishRule = `\nLANGUAGE RULE: You MUST write ALL content in English only. Even if the person's nationality, country, or name suggests another language, ALL text (job titles, descriptions, bullet points, skills, hobbies, interests, goals, achievements, everything) MUST be written entirely in English. NEVER use any other language.`;

        let prompt = '';
        if (sectionType === 'experience') {
          const firstWorkAgeCtx = context.first_work_age ? ` They started working at age ${context.first_work_age} and have approximately ${context.years_of_experience || 'several'} years of experience. Distribute the ${count} job entries evenly across this career span.` : '';
          prompt = `Generate EXACTLY ${count} complete, realistic work experience entries for ${name}, a ${title}${dob ? ` born ${dob}` : ''}${country ? ` in ${country}` : ''}.${firstWorkAgeCtx}
${experience ? `Existing experience context: ${experience}` : ''}
${skills ? `Known skills: ${skills}` : ''}
${languages ? `Languages: ${languages}` : ''}
${targetCompanyForSection ? `TARGET: This CV is for ${targetCompanyForSection}. Every bullet point MUST include keywords, skills, tools, and terminology that ${targetCompanyForSection} specifically looks for in job postings.` : ''}${noDupeRule}${hintRule}${dateFormatRule}

GOAL: Generate content that scores 95-100 on ATS scanners. Every word must serve ATS optimization.

For each entry provide:
- title: EXACT industry-standard job title that ATS systems recognize (use standard titles like "Senior Software Engineer", "ESL Instructor", not creative ones)
- company: realistic company/organization name
- dates: realistic date range in MM/YYYY format. The MOST RECENT (first) entry MUST end with "Present" (e.g. "03/2021 - Present"). Other entries use past dates (e.g. "01/2016 - 02/2021"). NO overlapping dates, chronologically ordered (most recent first). Distribute dates evenly across the career span starting from when they finished education.
- location: city and country of the position
- bullets: 3-4 concise achievement bullet points. EACH BULLET MUST:
  (1) Start with a strong action verb (Spearheaded, Implemented, Streamlined, Delivered, etc.)
  (2) Include a specific metric/number (e.g. "by 28%", "team of 15", "1,200+ hours")
  (3) Be ONE concise sentence — punchy and to the point, NOT a paragraph
  (4) Include 1-2 ATS keywords relevant to the role

IMPORTANT: You MUST return EXACTLY ${count} entries in the JSON array. Not fewer, not more — exactly ${count}.

Return as JSON array: [{"title":"...","company":"...","dates":"...","location":"...","bullets":["...","..."]}]
Return ONLY the JSON array, no other text.`;
        } else if (sectionType === 'education') {
          prompt = `Generate EXACTLY ${count} complete, realistic education entries for ${name}, a ${title}${dob ? ` born ${dob}` : ''}${country ? ` in ${country}` : ''}.
${education ? `Existing education context: ${education}` : ''}${noDupeRule}${hintRule}${dateFormatRule}

For each entry provide:
- degree: full degree name (e.g. "Bachelor of Science in Mathematics") — must be DIFFERENT from existing entries
- institution: realistic institution name — must be DIFFERENT from existing entries
- dates: realistic date range in MM/YYYY format (e.g. "09/2003 - 06/2007"), NO overlapping, chronologically ordered
- bullets: array of 2-3 bullet points (coursework highlights, honors, relevant activities)

IMPORTANT: You MUST return EXACTLY ${count} entries in the JSON array. Not fewer, not more — exactly ${count}.

Return as JSON array: [{"degree":"...","institution":"...","dates":"...","bullets":["...","..."]}]
Return ONLY the JSON array, no other text.`;
        } else if (sectionType === 'certifications') {
          prompt = `Generate EXACTLY ${count} complete, realistic, ATS-relevant certification entries for ${name}, a ${title}${country ? ` in ${country}` : ''}.
${skills ? `Known skills: ${skills}` : ''}${noDupeRule}${hintRule}${dateFormatRule}

For each entry provide:
- name: real, well-known certification name — must be DIFFERENT from existing entries
- issuer: organization that issues it
- date: realistic date in MM/YYYY format (e.g. "03/2020")
- bullets: array of 1-2 bullet points (key skills validated, relevance to role)

IMPORTANT: You MUST return EXACTLY ${count} entries in the JSON array. Not fewer, not more — exactly ${count}.

Return as JSON array: [{"name":"...","issuer":"...","date":"...","bullets":["...","..."]}]
Return ONLY the JSON array, no other text.`;
        } else if (sectionType === 'projects') {
          prompt = `Generate EXACTLY ${count} complete, realistic project entries for ${name}, a ${title}.
${skills ? `Known skills: ${skills}` : ''}${noDupeRule}${hintRule}${dateFormatRule}

For each entry provide:
- name: professional project name — must be DIFFERENT from existing entries
- bullets: array of 2-3 ATS-friendly bullet points describing impact and results
- tech: comma-separated list of technologies

IMPORTANT: You MUST return EXACTLY ${count} entries in the JSON array. Not fewer, not more — exactly ${count}.

Return as JSON array: [{"name":"...","bullets":["...","..."],"tech":"..."}]
Return ONLY the JSON array, no other text.`;
        } else if (sectionType === 'achievements') {
          const targetCompanyCtx = context.targetCompany || '';
          prompt = `Generate EXACTLY ${count} notable professional achievements for ${name}, a ${title}${country ? ` in ${country}` : ''}.
${experience ? `Experience context: ${experience}` : ''}
${skills ? `Known skills: ${skills}` : ''}
${targetCompanyCtx ? `Target company: ${targetCompanyCtx} — tailor achievements to be relevant for this company.` : ''}${noDupeRule}${hintRule}${dateFormatRule}

REQUIREMENTS: Each achievement MUST include specific numbers, metrics, or percentages (e.g. "Increased sales by 45%", "Reduced costs by $120K", "Led team of 15"). Make them ATS-optimized with strong action verbs. Each achievement must be UNIQUE and different from existing ones.

For each entry provide:
- title: concise achievement headline with quantified impact
- bullets: array of 1-2 bullet points with metrics and context
- date: realistic date in MM/YYYY format (e.g. "06/2020")

IMPORTANT: You MUST return EXACTLY ${count} entries in the JSON array. Not fewer, not more — exactly ${count}.

Return as JSON array: [{"title":"...","bullets":["...","..."],"date":"..."}]
Return ONLY the JSON array, no other text.`;
        } else if (sectionType === 'skills') {
          prompt = `Generate a comprehensive skills list for ${name}, a ${title}${country ? ` in ${country}` : ''}.
${experience ? `Work experience: ${experience}` : ''}
${skills ? `Known skills: ${skills}` : ''}
${education ? `Education: ${education}` : ''}${noDupeRule}${hintRule}

Generate two categories of skills:
1. technical: ${count * 5} hard/technical skills relevant to the role (tools, technologies, methodologies, certifications)
2. soft: ${count * 3} soft skills (leadership, communication, etc.)

IMPORTANT: Skills must be ATS-optimized — use exact industry-standard terms that applicant tracking systems recognize.

Return as JSON object: {"technical":["skill1","skill2",...],"soft":["skill1","skill2",...]}
Return ONLY the JSON object, no other text.`;
        } else if (sectionType === 'career_goals' || sectionType === 'summary') {
          prompt = `Write a professional summary / career goals statement for ${name}, a ${title}${country ? ` in ${country}` : ''}.
${experience ? `Work experience: ${experience}` : ''}
${skills ? `Known skills: ${skills}` : ''}
${education ? `Education: ${education}` : ''}
${targetCompanyForSection ? `TARGET: This CV is for ${targetCompanyForSection}. Tailor the summary to be relevant.` : ''}${hintRule}

REQUIREMENTS:
- 3-5 sentences, professional tone
- Include key ATS keywords for the ${title} role
- Mention years of experience, core competencies, and career direction
- Must score high on ATS scanners

Return as JSON object: {"summary":"the professional summary text here"}
Return ONLY the JSON object, no other text.`;
        } else if (sectionType === 'languages') {
          const nationality = context.nationality || '';
          prompt = `Generate EXACTLY ${count} language entries for ${name}, a ${title}${nationality ? ` of ${nationality} nationality` : ''}${country ? ` in ${country}` : ''}.
${noDupeRule}${hintRule}

Each language entry needs:
- name: the language name (e.g. "English", "French", "German")
- level: proficiency level — must be one of: Native, Fluent, Advanced, Intermediate, Basic

Consider the person's nationality and professional context when choosing languages. Prioritize languages most relevant to their career.

IMPORTANT: You MUST return EXACTLY ${count} entries in the JSON array. Not fewer, not more — exactly ${count}.

Return as JSON array: [{"name":"...","level":"..."}]
Return ONLY the JSON array, no other text.`;
        } else if (sectionType === 'personal_info') {
          const nationality = context.nationality || '';
          const gender = context.gender || '';
          prompt = `Generate realistic personal details for a CV for ${name}${dob ? `, born ${dob}` : ''}${nationality ? `, nationality: ${nationality}` : ''}${gender ? `, gender: ${gender}` : ''}${country ? `, located in ${country}` : ''}, who works as a ${title}.

Generate appropriate values for these fields based on the person's name, nationality, age, and cultural context:
- gender: (if not already provided) Male/Female based on name and cultural context
- nationality: (if not already provided) based on available context
- marital: realistic marital status for their age
- military: military service status appropriate for their country (e.g. "Completed" for countries with mandatory service like Turkey/South Korea/Greece, "N/A" for others)
- drivingLicense: appropriate license class (e.g. "Class B" or "Full License")
- visa: work permit status appropriate for their nationality and location

Return as JSON object: {"gender":"...","nationality":"...","marital":"...","military":"...","drivingLicense":"...","visa":"..."}
Return ONLY the JSON object, no other text.`;
        } else if (sectionType === 'hobbies') {
          prompt = `Generate a list of ${count} realistic, specific hobbies for ${name}, a ${title}${country ? ` in ${country}` : ''}.
${skills ? `Known skills/interests: ${skills}` : ''}${noDupeRule}${hintRule}

Consider the person's profession and background. Include a mix of active, creative, and intellectual hobbies that suit a professional in their field.

Return as JSON array of strings: ["hobby1","hobby2","hobby3",...]
Return ONLY the JSON array, no other text.`;
        } else if (sectionType === 'interests') {
          prompt = `Generate a list of ${count} professional and personal interests for ${name}, a ${title}${country ? ` in ${country}` : ''}.
${skills ? `Known skills: ${skills}` : ''}${experience ? `Work experience: ${experience}` : ''}${noDupeRule}${hintRule}

Include a mix of professional interests (related to their field) and personal interests. Be specific — avoid generic items like "technology" or "reading".

Return as JSON array of strings: ["interest1","interest2","interest3",...]
Return ONLY the JSON array, no other text.`;
        } else if (sectionType === 'goals') {
          prompt = `Write 2-3 career goals for ${name}, a ${title}${country ? ` in ${country}` : ''}.
${experience ? `Work experience: ${experience}` : ''}
${skills ? `Skills: ${skills}` : ''}${hintRule}

Write concise, realistic, forward-looking career goals. Each goal should be 1-2 sentences.

Return as JSON object: {"goals":"Goal 1. Goal 2. Goal 3."}
Return ONLY the JSON object, no other text.`;
        }

        // Append English-only rule to all section prompts (except languages which may have non-English names)
        if (sectionType !== 'languages') {
          prompt += englishRule;
        }

        // Helper: parse JSON entries from AI text response
        function parseEntriesFromText(text) {
          let jsonStr = text.replace(/```json\n?/g, '').replace(/```\n?/g, '').trim();
          const lastBracket = jsonStr.lastIndexOf('[');
          const lastBrace = jsonStr.lastIndexOf('{');
          if (lastBracket >= 0 && (lastBracket > lastBrace || lastBrace < 0)) {
            const closeIdx = jsonStr.lastIndexOf(']');
            if (closeIdx > lastBracket) {
              let depth = 0, startIdx = closeIdx;
              for (let i = closeIdx; i >= 0; i--) {
                if (jsonStr[i] === ']') depth++;
                else if (jsonStr[i] === '[') { depth--; if (depth === 0) { startIdx = i; break; } }
              }
              jsonStr = jsonStr.substring(startIdx, closeIdx + 1);
            }
          } else if (lastBrace >= 0) {
            const closeIdx = jsonStr.lastIndexOf('}');
            if (closeIdx > lastBrace) {
              let depth = 0, startIdx = closeIdx;
              for (let i = closeIdx; i >= 0; i--) {
                if (jsonStr[i] === '}') depth++;
                else if (jsonStr[i] === '{') { depth--; if (depth === 0) { startIdx = i; break; } }
              }
              jsonStr = jsonStr.substring(startIdx, closeIdx + 1);
            }
          }
          let parsed = JSON.parse(jsonStr);
          if (!Array.isArray(parsed)) parsed = [parsed];
          return parsed;
        }

        // Helper: sanitize entries — enforce field limits and strip corrupted content
        function sanitizeEntries(raw, secType) {
          const fieldLimits = { title: 100, company: 100, location: 80, dates: 30, date: 30, degree: 120, institution: 100, name: 120, issuer: 80, description: 500, tech: 200 };
          const corruptPatterns = /\*\*(Education|Skills|Work Experience|Certifications|Experience)\*\*|\[University Name\]|\[Graduation Date\]|\[Employment Dates\]|\[Certification Date\]/i;
          let cleaned = raw.map(entry => {
            const clean = {};
            for (const [k, v] of Object.entries(entry)) {
              if (typeof v === 'string') {
                let val = v.replace(/\*\*/g, '').trim();
                const max = fieldLimits[k] || 300;
                if (corruptPatterns.test(val)) val = '';
                else if (val.length > max) val = val.substring(0, max);
                clean[k] = val;
              } else if (Array.isArray(v)) {
                clean[k] = v.map(b => {
                  if (typeof b !== 'string') return b;
                  let bv = b.replace(/\*\*/g, '').replace(/^[-•]\s*/, '').trim();
                  return bv.length > 300 ? bv.substring(0, 300) : bv;
                }).filter(b => b && !corruptPatterns.test(b));
              } else {
                clean[k] = v;
              }
            }
            return clean;
          });
          cleaned = cleaned.filter(e => {
            if (secType === 'education') return e.degree || e.institution;
            if (secType === 'experience') return e.title || e.company;
            if (secType === 'certifications') return e.name;
            if (secType === 'projects') return e.name;
            if (secType === 'achievements') return e.title;
            if (secType === 'skills') return e.technical || e.soft;
            if (secType === 'career_goals' || secType === 'summary') return e.summary;
            return true;
          });
          return cleaned;
        }

        // Helper: get a short summary of an entry for dedup context
        function entrySummary(e, secType) {
          if (secType === 'education') return `${e.degree || ''} at ${e.institution || ''}`.trim();
          if (secType === 'experience') return `${e.title || ''} at ${e.company || ''}`.trim();
          if (secType === 'certifications') return `${e.name || ''}`.trim();
          if (secType === 'projects') return `${e.name || ''}`.trim();
          if (secType === 'achievements') return `${e.title || ''}`.trim();
          return JSON.stringify(e).substring(0, 60);
        }

        // Skills and career_goals return single objects, not arrays
        const isSingleObject = (sectionType === 'skills' || sectionType === 'career_goals' || sectionType === 'summary' || sectionType === 'goals');
        // Hobbies and interests return plain string arrays, not object arrays
        const isStringArray = (sectionType === 'hobbies' || sectionType === 'interests');

        // Accumulate entries with retry loop — if AI returns fewer than requested,
        // call again for the remainder, passing already-generated entries to avoid duplicates
        let allEntries = [];
        const maxAttempts = 4;
        let remaining = isSingleObject ? 1 : count;

        for (let attempt = 0; attempt < maxAttempts && remaining > 0; attempt++) {
          // On retry attempts, append dedup + count override to the original prompt
          let currentPrompt = prompt;
          if (attempt > 0 && !isSingleObject) {
            const accumulated = allEntries.map(e => entrySummary(e, sectionType)).join(', ');
            const combinedDupes = [existingEntries, accumulated].filter(Boolean).join(', ');
            currentPrompt += `\n\nADDITIONAL INSTRUCTION: You already generated these: [${combinedDupes}]. Now generate EXACTLY ${remaining} MORE entries that are COMPLETELY DIFFERENT from the above. Return ONLY the new entries as a JSON array.`;
          }

          try {
            const aiResult = await callAI(env, model, ATS_SYSTEM_PROMPT, currentPrompt, 2000);
            if (isStringArray) {
              // Parse as plain JSON array of strings
              let jsonStr = aiResult.text.replace(/```json\n?/g, '').replace(/```\n?/g, '').trim();
              const bracketStart = jsonStr.indexOf('[');
              const bracketEnd = jsonStr.lastIndexOf(']');
              if (bracketStart >= 0 && bracketEnd > bracketStart) {
                jsonStr = jsonStr.substring(bracketStart, bracketEnd + 1);
              }
              const parsed = JSON.parse(jsonStr);
              allEntries = Array.isArray(parsed) ? parsed.filter(s => typeof s === 'string' && s.trim()) : [];
              remaining = 0;
            } else if (isSingleObject) {
              // Parse as single JSON object
              let jsonStr = aiResult.text.replace(/```json\n?/g, '').replace(/```\n?/g, '').trim();
              const braceStart = jsonStr.indexOf('{');
              const braceEnd = jsonStr.lastIndexOf('}');
              if (braceStart >= 0 && braceEnd > braceStart) {
                jsonStr = jsonStr.substring(braceStart, braceEnd + 1);
              }
              const parsed = JSON.parse(jsonStr);
              allEntries = [parsed];
              remaining = 0;
            } else {
              const parsed = parseEntriesFromText(aiResult.text);
              const cleaned = sanitizeEntries(parsed, sectionType);
              if (cleaned.length > 0) {
                allEntries = allEntries.concat(cleaned.slice(0, remaining));
                remaining = count - allEntries.length;
              }
            }
            // Small delay between retry attempts to avoid hitting rate limits
            if (remaining > 0 && attempt < maxAttempts - 1) {
              await new Promise(r => setTimeout(r, 1500));
            }
          } catch (e) {
            // If all models fail, break out
            if (attempt >= 1) break;
          }
        }

        // If we still got nothing after all attempts, return error
        if (allEntries.length === 0) {
          return new Response(JSON.stringify({ error: 'Failed to generate entries after retries' }), { status: 500, headers: jsonHeaders });
        }

        // For string array types (hobbies, interests), return as entries array of strings
        if (isStringArray) {
          return new Response(JSON.stringify({ entries: allEntries, section_type: sectionType }), { headers: jsonHeaders });
        }

        // For single-object types, return the object directly (not wrapped in entries array)
        if (isSingleObject) {
          return new Response(JSON.stringify({ ...allEntries[0], section_type: sectionType }), { headers: jsonHeaders });
        }

        return new Response(JSON.stringify({ entries: allEntries, section_type: sectionType }), { headers: jsonHeaders });
      }

      // ═══════════════════════════════════════════════════════════
      // AUTH: Signup, Login, Profile
      // ═══════════════════════════════════════════════════════════

      if (path === '/api/signup' && request.method === 'POST') {
        const body = await request.json();
        const { email, password, fullName, dob, gender } = body;
        if (!email || !password) {
          return new Response(JSON.stringify({ error: 'Email and password are required' }), { status: 400, headers: jsonHeaders });
        }
        if (password.length < 6) {
          return new Response(JSON.stringify({ error: 'Password must be at least 6 characters' }), { status: 400, headers: jsonHeaders });
        }
        const emailKey = 'user:' + email.toLowerCase().trim();
        const existing = await env.CV_USERS.get(emailKey);
        if (existing) {
          return new Response(JSON.stringify({ error: 'An account with this email already exists' }), { status: 409, headers: jsonHeaders });
        }
        // Hash password
        const salt = crypto.getRandomValues(new Uint8Array(16));
        const saltHex = Array.from(salt).map(b => b.toString(16).padStart(2, '0')).join('');
        const passKey = await crypto.subtle.importKey('raw', new TextEncoder().encode(password), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
        const hash = await crypto.subtle.sign('HMAC', passKey, new TextEncoder().encode(saltHex));
        const hashHex = Array.from(new Uint8Array(hash)).map(b => b.toString(16).padStart(2, '0')).join('');

        const user = {
          email: email.toLowerCase().trim(),
          fullName: fullName || '',
          dob: dob || '',
          gender: gender || '',
          passwordHash: hashHex,
          salt: saltHex,
          createdAt: new Date().toISOString()
        };
        await env.CV_USERS.put(emailKey, JSON.stringify(user));

        // Generate token
        const token = await generateToken(user.email, env);
        return new Response(JSON.stringify({
          success: true,
          token,
          user: { email: user.email, fullName: user.fullName, dob: user.dob, gender: user.gender }
        }), { headers: jsonHeaders });
      }

      if (path === '/api/login' && request.method === 'POST') {
        const body = await request.json();
        const { email, password } = body;
        if (!email || !password) {
          return new Response(JSON.stringify({ error: 'Email and password are required' }), { status: 400, headers: jsonHeaders });
        }
        const emailKey = 'user:' + email.toLowerCase().trim();
        const userData = await env.CV_USERS.get(emailKey);
        if (!userData) {
          return new Response(JSON.stringify({ error: 'Invalid email or password' }), { status: 401, headers: jsonHeaders });
        }
        const user = JSON.parse(userData);
        // Verify password
        const passKey = await crypto.subtle.importKey('raw', new TextEncoder().encode(password), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
        const hash = await crypto.subtle.sign('HMAC', passKey, new TextEncoder().encode(user.salt));
        const hashHex = Array.from(new Uint8Array(hash)).map(b => b.toString(16).padStart(2, '0')).join('');
        if (hashHex !== user.passwordHash) {
          return new Response(JSON.stringify({ error: 'Invalid email or password' }), { status: 401, headers: jsonHeaders });
        }
        const token = await generateToken(user.email, env);
        return new Response(JSON.stringify({
          success: true,
          token,
          user: { email: user.email, fullName: user.fullName, dob: user.dob, gender: user.gender }
        }), { headers: jsonHeaders });
      }

      if (path === '/api/profile' && request.method === 'GET') {
        const authHeader = request.headers.get('Authorization') || '';
        const token = authHeader.replace('Bearer ', '');
        const email = await verifyToken(token, env);
        if (!email) {
          return new Response(JSON.stringify({ error: 'Invalid or expired token' }), { status: 401, headers: jsonHeaders });
        }
        const userData = await env.CV_USERS.get('user:' + email);
        if (!userData) {
          return new Response(JSON.stringify({ error: 'User not found' }), { status: 404, headers: jsonHeaders });
        }
        const user = JSON.parse(userData);
        return new Response(JSON.stringify({
          user: { email: user.email, fullName: user.fullName, dob: user.dob, gender: user.gender }
        }), { headers: jsonHeaders });
      }

      if (path === '/api/profile' && request.method === 'POST') {
        const authHeader = request.headers.get('Authorization') || '';
        const token = authHeader.replace('Bearer ', '');
        const email = await verifyToken(token, env);
        if (!email) {
          return new Response(JSON.stringify({ error: 'Invalid or expired token' }), { status: 401, headers: jsonHeaders });
        }
        const userData = await env.CV_USERS.get('user:' + email);
        if (!userData) {
          return new Response(JSON.stringify({ error: 'User not found' }), { status: 404, headers: jsonHeaders });
        }
        const user = JSON.parse(userData);
        const body = await request.json();
        if (body.fullName !== undefined) user.fullName = body.fullName;
        if (body.dob !== undefined) user.dob = body.dob;
        if (body.gender !== undefined) user.gender = body.gender;
        await env.CV_USERS.put('user:' + email, JSON.stringify(user));
        return new Response(JSON.stringify({
          success: true,
          user: { email: user.email, fullName: user.fullName, dob: user.dob, gender: user.gender }
        }), { headers: jsonHeaders });
      }

      // Translate CV content
      if (path === '/translate' && request.method === 'POST') {
        const body = await request.json();
        const cvData = body.cv_data;
        const targetLang = body.target_language || 'English';
        const model = body.model || 'crog';

        if (!cvData) {
          return new Response(JSON.stringify({ error: 'CV data required' }), { status: 400, headers: jsonHeaders });
        }

        // Strip non-translatable fields to reduce payload size and avoid timeout
        const trimmed = {};
        if (cvData.personal) trimmed.personal = { name: cvData.personal.name, title: cvData.personal.title, nationality: cvData.personal.nationality };
        if (cvData.contact) trimmed.contact = cvData.contact;
        if (cvData.summary) trimmed.summary = cvData.summary;
        if (cvData.experience) trimmed.experience = cvData.experience;
        if (cvData.education) trimmed.education = cvData.education;
        if (cvData.skills) trimmed.skills = cvData.skills;
        if (cvData.softSkills) trimmed.softSkills = cvData.softSkills;
        if (cvData.languages) trimmed.languages = cvData.languages;
        if (cvData.certifications) trimmed.certifications = cvData.certifications;
        if (cvData.achievements) trimmed.achievements = cvData.achievements;
        if (cvData.projects) trimmed.projects = cvData.projects;
        if (cvData.goals) trimmed.goals = cvData.goals;
        if (cvData.hobbies) trimmed.hobbies = cvData.hobbies;
        if (cvData.interests) trimmed.interests = cvData.interests;
        if (cvData.customSidebar) trimmed.customSidebar = cvData.customSidebar;
        if (cvData.customMain) trimmed.customMain = cvData.customMain;

        const translatePrompt = `Translate ALL text content of this CV into ${targetLang}. Make the language smooth, professional, and natural-sounding — not a literal word-for-word translation.

Rules:
- Translate all text fields (name can stay, but title, summary, experience bullets, education, skills, etc. should be translated)
- ALSO translate section headers. Add a "sectionHeaders" object with translations for: "Personal", "Summary", "Professional Summary", "Experience", "Work Experience", "Education", "Skills", "Technical Skills", "Soft Skills", "Languages", "Certifications", "Achievements", "Projects", "Goals", "Career Goals", "Hobbies", "Interests", "Contact"
- Keep the same JSON structure
- Keep dates, numbers, and proper nouns (company names, university names) as-is unless they have well-known translations
- Make it read naturally in ${targetLang} — like a native speaker wrote it
- Return ONLY the JSON object, no explanations

CV Data:
${JSON.stringify(trimmed)}`;

        const transResult = await callAI(env, model, 'You are a professional CV translator. Return ONLY valid JSON, no markdown fences, no explanations.', translatePrompt, 4096);
        const translated = transResult.text;
        
        try {
          let parsed = null;
          // Strip markdown code fences if present
          let cleaned = translated.replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/i, '').trim();
          try { parsed = JSON.parse(cleaned); } catch (e) {
            // Try extracting JSON object from surrounding text
            const jsonMatch = cleaned.match(/\{[\s\S]*\}/);
            if (jsonMatch) {
              try { parsed = JSON.parse(jsonMatch[0]); } catch (e2) {
                // Try to fix truncated JSON by closing open braces/brackets
                let attempt = jsonMatch[0];
                let openBraces = (attempt.match(/\{/g) || []).length - (attempt.match(/\}/g) || []).length;
                let openBrackets = (attempt.match(/\[/g) || []).length - (attempt.match(/\]/g) || []).length;
                while (openBrackets > 0) { attempt += ']'; openBrackets--; }
                while (openBraces > 0) { attempt += '}'; openBraces--; }
                try { parsed = JSON.parse(attempt); } catch (e3) { /* give up */ }
              }
            }
          }
          if (!parsed) {
            return new Response(JSON.stringify({ error: 'Translation produced invalid JSON', raw: translated.substring(0, 500) }), { status: 500, headers: jsonHeaders });
          }
          // Merge back non-translatable fields from original
          if (cvData.colors) parsed.colors = cvData.colors;
          if (cvData.fonts) parsed.fonts = cvData.fonts;
          if (cvData.photo) parsed.photo = cvData.photo;
          if (cvData.sidebarOrder) parsed.sidebarOrder = cvData.sidebarOrder;
          if (cvData.mainOrder) parsed.mainOrder = cvData.mainOrder;
          if (cvData.sectionVisibility) parsed.sectionVisibility = cvData.sectionVisibility;
          if (cvData.showOnCv) parsed.showOnCv = cvData.showOnCv;
          if (cvData.fontSizes) parsed.fontSizes = cvData.fontSizes;
          if (cvData.fontColors) parsed.fontColors = cvData.fontColors;
          if (cvData.aiModel) parsed.aiModel = cvData.aiModel;
          if (cvData.iconAvatar) parsed.iconAvatar = cvData.iconAvatar;
          return new Response(JSON.stringify({ translated_data: parsed, usage: transResult.usage }), { headers: jsonHeaders });
        } catch (e) {
          return new Response(JSON.stringify({ error: 'Translation failed: ' + e.message }), { status: 500, headers: jsonHeaders });
        }
      }

      return new Response(JSON.stringify({ error: 'Not found' }), { status: 404, headers: jsonHeaders });

    } catch (e) {
      return new Response(JSON.stringify({ error: e.message }), { status: 500, headers: jsonHeaders });
    }
  }
};

// Simple token generation/verification using HMAC
async function generateToken(email, env) {
  const payload = JSON.stringify({ email, exp: Date.now() + 30 * 24 * 60 * 60 * 1000 }); // 30 days
  const key = await crypto.subtle.importKey('raw', new TextEncoder().encode(env.OPENAI_API_KEY.slice(0, 32)), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
  const sig = await crypto.subtle.sign('HMAC', key, new TextEncoder().encode(payload));
  const sigHex = Array.from(new Uint8Array(sig)).map(b => b.toString(16).padStart(2, '0')).join('');
  return btoa(payload) + '.' + sigHex;
}

async function verifyToken(token, env) {
  try {
    const [payloadB64, sigHex] = token.split('.');
    if (!payloadB64 || !sigHex) return null;
    const payload = atob(payloadB64);
    const key = await crypto.subtle.importKey('raw', new TextEncoder().encode(env.OPENAI_API_KEY.slice(0, 32)), { name: 'HMAC', hash: 'SHA-256' }, false, ['verify']);
    const sig = new Uint8Array(sigHex.match(/.{2}/g).map(h => parseInt(h, 16)));
    const valid = await crypto.subtle.verify('HMAC', key, sig, new TextEncoder().encode(payload));
    if (!valid) return null;
    const data = JSON.parse(payload);
    if (data.exp < Date.now()) return null;
    return data.email;
  } catch (e) {
    return null;
  }
}
