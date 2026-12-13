import {
  Atom,
  BookMarked,
  BookOpen,
  Brain,
  Briefcase,
  Calculator,
  Camera,
  ChefHat,
  Code,
  Dna,
  Drama,
  Dumbbell,
  FlaskConical,
  Globe,
  Hammer,
  HeartPulse,
  Landmark,
  Languages,
  Laptop,
  Leaf,
  Mic,
  Music,
  Palette,
  PenTool,
  Pi,
  Scale,
  Shapes,
  Sigma,
  SquareFunction,
  Telescope,
  TrendingUp,
  Users,
  type LucideIcon,
} from 'lucide-react';

/**
 * Icons for school subjects, matched on the course title first, then on the
 * RosarioSIS subject. The first matching rule wins, so specific ones come first.
 */
const RULES: [RegExp, LucideIcon][] = [
  [/geometr|trigonometr/i, Shapes],
  [/calculus/i, Sigma],
  [/algebra|pre-?calc|function/i, SquareFunction],
  [/statistic|probabilit/i, Pi],
  [/math|arithmetic|numeracy/i, Calculator],
  [/chemi/i, FlaskConical],
  [/physic/i, Atom],
  [/biolog|anatomy|genetic|life science/i, Dna],
  [/astronom|space|earth science/i, Telescope],
  [/environment|ecolog|agricult|botan/i, Leaf],
  [/psycholog|sociolog/i, Brain],
  [/science|stem/i, FlaskConical],
  [/computer|programming|coding|software/i, Code],
  [/technolog|robotic|digital|keyboard/i, Laptop],
  [/econom|financ|accounting/i, TrendingUp],
  [/business|marketing|entrepreneur/i, Briefcase],
  [/government|civics|law|politic/i, Scale],
  [/geograph|world/i, Globe],
  [/histor|social studies|humanit/i, Landmark],
  [/spanish|french|german|latin|chinese|mandarin|japanese|italian|arabic|language|esl|ell/i, Languages],
  [/journalism|creative writing|writing|composition/i, PenTool],
  [/english|literature|reading|ela\b|language arts/i, BookOpen],
  [/speech|debate/i, Mic],
  [/theat|drama|acting/i, Drama],
  [/music|band|choir|chorus|orchestra/i, Music],
  [/photo|film|video/i, Camera],
  [/art|design|draw|paint|ceramic/i, Palette],
  [/physical ed|\bp\.?e\.?\b|fitness|athletic|sport|gym/i, Dumbbell],
  [/health|nursing|medic/i, HeartPulse],
  [/culinary|cooking|food|nutrition/i, ChefHat],
  [/wood|shop|construction|automotive|engineering/i, Hammer],
  [/advisory|homeroom|seminar|study hall|counsel/i, Users],
];

export function subjectIcon(courseTitle: string, subject = ''): LucideIcon {
  for (const text of [courseTitle, subject]) {
    for (const [re, icon] of RULES) if (re.test(text)) return icon;
  }
  return BookMarked;
}

export function SubjectIcon({ courseTitle, subject, size = 18 }: { courseTitle: string; subject?: string; size?: number }) {
  const I = subjectIcon(courseTitle, subject);
  return <I size={size} strokeWidth={1.8} aria-hidden="true" focusable="false" />;
}
