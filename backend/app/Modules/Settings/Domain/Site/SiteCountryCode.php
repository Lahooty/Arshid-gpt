<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

enum SiteCountryCode: string
{
    case AF='AF'; case AL='AL'; case DZ='DZ'; case AD='AD'; case AO='AO'; case AG='AG'; case AR='AR'; case AM='AM'; case AU='AU'; case AT='AT'; case AZ='AZ';
    case BS='BS'; case BH='BH'; case BD='BD'; case BB='BB'; case BY='BY'; case BE='BE'; case BZ='BZ'; case BJ='BJ'; case BT='BT'; case BO='BO'; case BA='BA'; case BW='BW'; case BR='BR'; case BN='BN'; case BG='BG'; case BF='BF'; case BI='BI';
    case CV='CV'; case KH='KH'; case CM='CM'; case CA='CA'; case CF='CF'; case TD='TD'; case CL='CL'; case CN='CN'; case CO='CO'; case KM='KM'; case CG='CG'; case CD='CD'; case CR='CR'; case CI='CI'; case HR='HR'; case CU='CU'; case CY='CY'; case CZ='CZ';
    case DK='DK'; case DJ='DJ'; case DM='DM'; case DO='DO'; case EC='EC'; case EG='EG'; case SV='SV'; case GQ='GQ'; case ER='ER'; case EE='EE'; case SZ='SZ'; case ET='ET'; case FJ='FJ'; case FI='FI'; case FR='FR';
    case GA='GA'; case GM='GM'; case GE='GE'; case DE='DE'; case GH='GH'; case GR='GR'; case GD='GD'; case GT='GT'; case GN='GN'; case GW='GW'; case GY='GY'; case HT='HT'; case HN='HN'; case HU='HU';
    case IS='IS'; case IN='IN'; case ID='ID'; case IR='IR'; case IQ='IQ'; case IE='IE'; case IL='IL'; case IT='IT'; case JM='JM'; case JP='JP'; case JO='JO';
    case KZ='KZ'; case KE='KE'; case KI='KI'; case KP='KP'; case KR='KR'; case KW='KW'; case KG='KG'; case LA='LA'; case LV='LV'; case LB='LB'; case LS='LS'; case LR='LR'; case LY='LY'; case LI='LI'; case LT='LT'; case LU='LU';
    case MG='MG'; case MW='MW'; case MY='MY'; case MV='MV'; case ML='ML'; case MT='MT'; case MH='MH'; case MR='MR'; case MU='MU'; case MX='MX'; case FM='FM'; case MD='MD'; case MC='MC'; case MN='MN'; case ME='ME'; case MA='MA'; case MZ='MZ'; case MM='MM';
    case NA='NA'; case NR='NR'; case NP='NP'; case NL='NL'; case NZ='NZ'; case NI='NI'; case NE='NE'; case NG='NG'; case MK='MK'; case NO='NO'; case OM='OM';
    case PK='PK'; case PW='PW'; case PA='PA'; case PG='PG'; case PY='PY'; case PE='PE'; case PH='PH'; case PL='PL'; case PT='PT'; case QA='QA'; case RO='RO'; case RU='RU'; case RW='RW';
    case KN='KN'; case LC='LC'; case VC='VC'; case WS='WS'; case SM='SM'; case ST='ST'; case SA='SA'; case SN='SN'; case RS='RS'; case SC='SC'; case SL='SL'; case SG='SG'; case SK='SK'; case SI='SI'; case SB='SB'; case SO='SO'; case ZA='ZA'; case SS='SS';
    case ES='ES'; case LK='LK'; case SD='SD'; case SR='SR'; case SE='SE'; case CH='CH'; case SY='SY'; case TJ='TJ'; case TZ='TZ'; case TH='TH'; case TL='TL'; case TG='TG'; case TO='TO'; case TT='TT'; case TN='TN'; case TR='TR'; case TM='TM'; case TV='TV';
    case UG='UG'; case UA='UA'; case AE='AE'; case GB='GB'; case US='US'; case UY='UY'; case UZ='UZ'; case VU='VU'; case VE='VE'; case VN='VN'; case YE='YE'; case ZM='ZM'; case ZW='ZW'; case PS='PS'; case VA='VA';
}
