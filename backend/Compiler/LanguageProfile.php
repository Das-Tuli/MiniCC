<?php
/**
 * LanguageProfile - lexical rules and vocabulary for each supported language.
 * The Lexer, Parser and SemanticAnalyzer are generic engines driven by these profiles,
 * so each language keeps its own keywords, operators, literals and library knowledge.
 */
class LanguageProfile
{
    public static function get(string $lang): array
    {
        switch ($lang) {
            case 'c':    return self::c();
            case 'cpp':  return self::cpp();
            case 'java': return self::java();
        }
        throw new InvalidArgumentException("Unsupported language: $lang");
    }

    public static function supported(): array
    {
        return ['c' => 'C', 'cpp' => 'C++', 'java' => 'Java'];
    }

    private static function c(): array
    {
        $types = ['int','char','float','double','void','long','short','signed','unsigned','_Bool'];
        return [
            'id' => 'c', 'name' => 'C',
            'keywords' => array_merge($types, ['auto','break','case','const','continue','default','do','else','enum',
                'extern','for','goto','if','inline','register','restrict','return','sizeof','static','struct',
                'switch','typedef','union','volatile','while']),
            'types' => $types,
            'modifiers' => ['const','static','extern','register','volatile','inline','signed','unsigned'],
            'literals' => ['true' => 'BOOLEAN_CONSTANT', 'false' => 'BOOLEAN_CONSTANT', 'NULL' => 'NULL_CONSTANT'],
            'operators' => ['<<=','>>=','...','->','++','--','<<','>>','<=','>=','==','!=','&&','||','+=','-=','*=','/=','%=','&=','|=','^=',
                '+','-','*','/','%','=','<','>','!','&','|','^','~','?',':','.'],
            'delimiters' => ['(',')','{','}','[',']',';',','],
            'preprocessor' => true, 'annotations' => false, 'scope_op' => false,
            'suffixes' => 'uUlLfF',
            'knownTypes' => ['size_t','FILE','bool','int8_t','int16_t','int32_t','int64_t','uint8_t','uint16_t','uint32_t','uint64_t','time_t','ptrdiff_t'],
            'library' => [
                'printf','scanf','puts','gets','fgets','fputs','putchar','getchar','sprintf','snprintf','sscanf','fprintf','fscanf',
                'fopen','fclose','fread','fwrite','fflush','perror','remove','rename','stdin','stdout','stderr','EOF','NULL',
                'malloc','calloc','realloc','free','exit','abort','atoi','atof','atol','strtol','strtod','rand','srand','abs','labs','qsort','bsearch','system','getenv',
                'strlen','strcpy','strncpy','strcat','strncat','strcmp','strncmp','strchr','strrchr','strstr','strtok','memcpy','memmove','memset','memcmp',
                'toupper','tolower','isalpha','isdigit','isalnum','isspace','isupper','islower','ispunct',
                'sqrt','pow','sin','cos','tan','asin','acos','atan','atan2','exp','log','log10','ceil','floor','fabs','fmod','round','trunc','cbrt','hypot',
                'time','clock','difftime','CLOCKS_PER_SEC','INT_MAX','INT_MIN','UINT_MAX','LONG_MAX','LONG_MIN','CHAR_BIT','RAND_MAX','DBL_MAX','FLT_MAX','M_PI','M_E','EXIT_SUCCESS','EXIT_FAILURE',
                'assert','va_start','va_end','va_arg','va_list','bool','true','false','offsetof',
            ],
            'returns' => [
                'printf'=>'int','scanf'=>'int','puts'=>'int','strlen'=>'long','strcmp'=>'int','strncmp'=>'int','atoi'=>'int','atof'=>'double','abs'=>'int',
                'sqrt'=>'double','pow'=>'double','sin'=>'double','cos'=>'double','tan'=>'double','exp'=>'double','log'=>'double','log10'=>'double',
                'ceil'=>'double','floor'=>'double','fabs'=>'double','fmod'=>'double','round'=>'double','rand'=>'int','getchar'=>'int',
                'toupper'=>'int','tolower'=>'int','isalpha'=>'int','isdigit'=>'int','isalnum'=>'int','isspace'=>'int','time'=>'long',
            ],
        ];
    }

    private static function cpp(): array
    {
        $types = ['int','char','float','double','void','long','short','signed','unsigned','bool','wchar_t','auto'];
        return [
            'id' => 'cpp', 'name' => 'C++',
            'keywords' => array_merge($types, ['alignas','asm','break','case','catch','class','const','constexpr','const_cast','continue',
                'decltype','default','delete','do','dynamic_cast','else','enum','explicit','export','extern','final','for','friend','goto','if',
                'inline','mutable','namespace','new','noexcept','nullptr','operator','override','private','protected','public','register',
                'reinterpret_cast','return','sizeof','static','static_assert','static_cast','struct','switch','template','this','thread_local',
                'throw','try','typedef','typeid','typename','union','using','virtual','volatile','while']),
            'types' => $types,
            'modifiers' => ['const','static','extern','register','volatile','inline','signed','unsigned','constexpr','mutable','virtual','explicit','friend'],
            'literals' => ['true' => 'BOOLEAN_CONSTANT', 'false' => 'BOOLEAN_CONSTANT', 'nullptr' => 'NULL_CONSTANT', 'NULL' => 'NULL_CONSTANT'],
            'operators' => ['<<=','>>=','->*','...','->','::','++','--','<<','>>','<=','>=','==','!=','&&','||','+=','-=','*=','/=','%=','&=','|=','^=',
                '+','-','*','/','%','=','<','>','!','&','|','^','~','?',':','.'],
            'delimiters' => ['(',')','{','}','[',']',';',','],
            'preprocessor' => true, 'annotations' => false, 'scope_op' => true,
            'suffixes' => 'uUlLfF',
            'knownTypes' => ['string','vector','map','unordered_map','set','unordered_set','list','deque','stack','queue','priority_queue','pair','array',
                'size_t','ostream','istream','ifstream','ofstream','stringstream','istringstream','ostringstream','unique_ptr','shared_ptr','tuple','bitset','iterator'],
            'library' => [
                'std','cout','cin','cerr','clog','endl','string','vector','map','set','pair','make_pair','sort','reverse','swap','min','max','abs','getline','to_string',
                'stoi','stol','stod','stof','sqrt','pow','sin','cos','tan','exp','log','log10','ceil','floor','fabs','fmod','round','begin','end','find','count','accumulate',
                'printf','scanf','puts','strlen','strcmp','strcpy','malloc','free','exit','rand','srand','time','memset','memcpy','toupper','tolower','isalpha','isdigit',
                'fixed','setprecision','setw','left','right','boolalpha','make_unique','make_shared','move','NULL','nullptr','INT_MAX','INT_MIN','LONG_MAX','M_PI',
                'numeric_limits','unique','lower_bound','upper_bound','binary_search','fill','iota','for_each','getchar','putchar','sprintf','atoi','atof','cbrt','hypot',
                'exception','runtime_error','logic_error','invalid_argument','out_of_range','domain_error','length_error','overflow_error','underflow_error','range_error','bad_alloc','bad_cast',
                'unordered_map','unordered_set','multimap','multiset','list','deque','stack','queue','priority_queue','array','tuple','get','tie','make_tuple','bitset','optional','variant',
                'min_element','max_element','next_permutation','prev_permutation','sort_heap','make_heap','push_heap','pop_heap','partial_sum','adjacent_difference','inner_product','transform',
                'copy','copy_if','remove','remove_if','replace','all_of','any_of','none_of','equal','mismatch','rotate','shuffle','random_shuffle','nth_element','partition','stable_sort','is_sorted',
                'ios','ios_base','sync_with_stdio','cerr','clog','flush','ws','skipws','noskipws','dec','hex','oct','setfill','showpoint','noshowpoint','scientific','uppercase','internal',
                'ifstream','ofstream','fstream','stringstream','istringstream','ostringstream','istream','ostream','streambuf','string_view','wstring','to_wstring','stoll','stoull','stold','stoul',
                'chrono','this_thread','thread','mutex','lock_guard','unique_lock','atomic','future','async','sleep_for','sleep_until','duration','steady_clock','system_clock','high_resolution_clock',
                'size_t','ptrdiff_t','int8_t','int16_t','int32_t','int64_t','uint8_t','uint16_t','uint32_t','uint64_t','INT_MAX','INT_MIN','UINT_MAX','LLONG_MAX','LLONG_MIN','DBL_MAX','FLT_MAX',
                'swap','forward','declval','exchange','plus','minus','multiplies','divides','greater','less','equal_to','not_equal_to','function','bind','ref','cref','hash','pow','abs','labs','llabs',
                'isupper','islower','isalnum','isspace','ispunct','toupper','tolower','floor','ceil','round','trunc','fmax','fmin','exp2','log2','sinh','cosh','tanh','asin','acos','atan','atan2','M_E','assert',
                'strncpy','strcat','strncat','strncmp','strchr','strrchr','strstr','strtok','memmove','memcmp','calloc','realloc','atol','strtol','strtod','abort','system','getenv','EOF','stdin','stdout','stderr','fprintf','sscanf','snprintf','fgets','fputs','fflush','FILE','clock','CLOCKS_PER_SEC','difftime','srand',
            ],
            'returns' => ['sqrt'=>'double','pow'=>'double','strlen'=>'long','abs'=>'int','to_string'=>'string','stoi'=>'int','stod'=>'double','fabs'=>'double','floor'=>'double','ceil'=>'double'],
        ];
    }

    private static function java(): array
    {
        $types = ['int','char','float','double','void','long','short','byte','boolean'];
        return [
            'id' => 'java', 'name' => 'Java',
            'keywords' => array_merge($types, ['abstract','assert','break','case','catch','class','const','continue','default','do','else','enum',
                'extends','final','finally','for','goto','if','implements','import','instanceof','interface','native','new','package','private',
                'protected','public','return','static','strictfp','super','switch','synchronized','this','throw','throws','transient','try',
                'volatile','while']),
            'types' => $types,
            'modifiers' => ['public','private','protected','static','final','abstract','native','synchronized','transient','volatile','strictfp','default'],
            'literals' => ['true' => 'BOOLEAN_CONSTANT', 'false' => 'BOOLEAN_CONSTANT', 'null' => 'NULL_CONSTANT'],
            'operators' => ['>>>=','<<=','>>=','>>>','->','::','++','--','<<','>>','<=','>=','==','!=','&&','||','+=','-=','*=','/=','%=','&=','|=','^=',
                '+','-','*','/','%','=','<','>','!','&','|','^','~','?',':','.'],
            'delimiters' => ['(',')','{','}','[',']',';',','],
            'preprocessor' => false, 'annotations' => true, 'scope_op' => false,
            'suffixes' => 'lLfFdD',
            'knownTypes' => ['String','Integer','Double','Float','Long','Short','Byte','Character','Boolean','Object','Number','Math','System','Scanner','List','ArrayList',
                'LinkedList','Map','HashMap','TreeMap','LinkedHashMap','Set','HashSet','TreeSet','Queue','Deque','ArrayDeque','Stack','Vector','PriorityQueue','Iterator',
                'Arrays','Collections','Random','StringBuilder','StringBuffer','BufferedReader','InputStreamReader','IOException','Exception','RuntimeException',
                'Thread','Runnable','Optional','Comparable','Comparator','Objects'],
            'library' => [
                'System','Math','String','Integer','Double','Float','Long','Short','Byte','Character','Boolean','Object','Scanner','List','ArrayList','LinkedList','Map','HashMap',
                'TreeMap','Set','HashSet','TreeSet','Queue','Deque','ArrayDeque','Stack','Vector','PriorityQueue','Arrays','Collections','Random','StringBuilder','StringBuffer',
                'BufferedReader','InputStreamReader','IOException','Exception','RuntimeException','Thread','Objects','Optional','args','length','out','in','err',
            ],
            'returns' => [],
        ];
    }
}
