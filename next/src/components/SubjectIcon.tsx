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
  Utensils,
  type LucideIcon,
} from 'lucide-react';

/**
 * Icons for school subjects, matched on the course title first, then on the
 * RosarioSIS subject. The first matching rule wins, so specific ones come first.
 */
const RULES: [RegExp, LucideIcon][] = [
  [/\blunch|breakfast|cafeteria/i, Utensils],
  [/advisory|homeroom|seminar|study hall|counsel/i, Users],
  [/geometr|trigonometr/i, Shapes],
  [/calculus/i, Sigma],
  [/algebra|pre-?calc|\bfunctions?\b/i, SquareFunction],
  [/statistic|probabilit/i, Pi],
  [/\bmath|arithmetic|numeracy/i, Calculator],
  [/computer|programming|coding|software/i, Code],
  [/chemi/i, FlaskConical],
  [/physics/i, Atom],
  [/biolog|anatomy|genetic|life science/i, Dna],
  [/astronom|\bspace\b|earth science/i, Telescope],
  [/environment|ecolog|agricult|botan/i, Leaf],
  [/psycholog|sociolog/i, Brain],
  [/science|\bstem\b/i, FlaskConical],
  [/engineering|woodwork|\bwood\b|\bshop\b|construction|automotive|welding/i, Hammer],
  [/technolog|robotic|digital|keyboarding/i, Laptop],
  [/econom|financ|accounting/i, TrendingUp],
  [/business|marketing|entrepreneur/i, Briefcase],
  [/government|civics|\blaw\b|politic/i, Scale],
  [/histor|social studies|humanit/i, Landmark],
  [/second language|\besl\b|\besol\b|\bell\b/i, Languages],
  // A named language before English: "AP Spanish Literature" is a language course.
  [/spanish|french|german|latin\b|chinese|mandarin|japanese|italian|arabic|russian|portuguese|korean|hebrew|greek|american sign|\basl\b|world language|foreign language/i, Languages],
  [/english|literature|reading|\bela\b|language arts/i, BookOpen],
  [/language/i, Languages],
  [/geograph|\bworld\b/i, Globe],
  [/journalism|writing|composition/i, PenTool],
  [/speech|debate/i, Mic],
  [/theat|drama|acting/i, Drama],
  [/music|\bband\b|choir|chor(us|al)|orchestra|symphon|ensemble|\bwinds?\b|jazz|percussion|guitar|piano|strings|brass|vocal|a cappella|marching|philharmonic|concert/i, Music],
  [/photo|\bfilm|video/i, Camera],
  [/culinary|cooking|\bfoods?\b|nutrition/i, ChefHat],
  [/\barts?\b|design|drawing|painting|ceramic/i, Palette],
  [/physical ed|\bp\.?e\.?(?![a-z])|fitness|athletic|\bsports?\b|\bgym\b/i, Dumbbell],
  [/health|wellness|nursing|medic/i, HeartPulse],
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

const SUBJECT_COLORS = ['#3F7CC4', '#2E9C8F', '#C0582E', '#7E57C2', '#5B8C2A', '#B8860B', '#AD3B6B', '#3A6E8F', '#6D6D6D', '#00838F'];

/** A subject's color, the same everywhere (schedule chips, tiles, course picker). */
export const subjectColor = (id: number) => SUBJECT_COLORS[id % SUBJECT_COLORS.length];
