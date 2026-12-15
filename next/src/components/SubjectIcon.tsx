import {
  Atom,
  Baseball,
  Basketball,
  Bike,
  Bone,
  BowArrow,
  BoxingGlove,
  Football,
  FootballHelmet,
  GolfBall,
  HandFist,
  HockeyStick,
  IceSkate,
  Medal,
  MountainSnow,
  PersonRunning,
  PersonSwimming,
  RugbyBall,
  Sailboat,
  Salad,
  Shuttlecock,
  Swords,
  Target,
  TennisBall,
  Timer,
  TreePalm,
  Trophy,
  Video,
  Volleyball,
  Whistle,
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
  // The school's Hawaiian-themed homeroom.
  [/\bohana\b|\baloha\b|hawai/i, TreePalm],
  [/advisory|homeroom|seminar|study hall|counsel/i, Users],
  // Sports, before the academic rules: "Sports Marketing" or "Sports Psychology"
  // belong to the sport, and a team's subject ("Soccer (Girls)") names it.
  // lucide's Football is the soccer ball: American football gets the helmet.
  [/soccer|futsal|\bfútbol/i, Football],
  [/basketball/i, Basketball],
  [/volleyball/i, Volleyball],
  [/baseball|softball/i, Baseball],
  [/rugby/i, RugbyBall],
  [/football/i, FootballHelmet],
  [/tennis|pickleball|ping ?pong|squash|racquet/i, TennisBall],
  [/badminton/i, Shuttlecock],
  [/\bgolf/i, GolfBall],
  [/hockey|lacrosse/i, HockeyStick],
  [/skating/i, IceSkate],
  [/track (and|&) field|cross[- ]country|^track\b|\bxc\b|sprint|hurdle|distance running|\brunning\b|marathon/i, PersonRunning],
  [/swim|diving|water polo|aquatic/i, PersonSwimming],
  [/boxing/i, BoxingGlove],
  [/wrestling|martial|judo|karate|jiu[- ]?jitsu|taekwondo|\bmma\b/i, HandFist],
  [/fencing/i, Swords],
  [/archery/i, BowArrow],
  [/shooting|riflery|marksman/i, Target],
  [/cycling|\bbike|mountain biking/i, Bike],
  [/\bski(s|ing)?\b|snowboard|climbing/i, MountainSnow],
  [/rowing|\bcrew\b|sailing|paddl|kayak|canoe/i, Sailboat],
  [/gymnastic|cheer/i, Medal],
  [/strength|conditioning|weight ?(lifting|training|room)|powerlifting/i, Dumbbell],
  [/speed|agility|plyometric/i, Timer],
  [/sports? medicine|athletic training|injur|rehab|physical therap|kinesiolog/i, Bone],
  [/sports? nutrition|nutrition/i, Salad],
  [/film study|game film|video analysis|scouting/i, Video],
  [/coaching|officiat|referee/i, Whistle],
  [/sports? (management|marketing|business|media|journalism|broadcast)|athletic (department|admin)/i, Trophy],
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
  [/culinary|cooking|\bfoods?\b/i, ChefHat],
  [/\barts?\b|design|drawing|painting|ceramic/i, Palette],
  [/physical ed|\bp\.?e\.?(?![a-z])|fitness|athletic|\bsports?\b|\bgym\b/i, Dumbbell],
  [/health|wellness|nursing|medic/i, HeartPulse],
];

/**
 * Only when neither the course title nor the subject matched a rule:
 * "Varsity Boys" in the Soccer subject gets the soccer icon.
 */
const FALLBACK: [RegExp, LucideIcon][] = [
  [/varsity|\bjv\b|junior varsity|athletics|\bteam\b/i, Trophy],
];

export function subjectIcon(courseTitle: string, subject = ''): LucideIcon {
  for (const rules of [RULES, FALLBACK]) {
    for (const text of [courseTitle, subject]) {
      for (const [re, icon] of rules) if (re.test(text)) return icon;
    }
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
