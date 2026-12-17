<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodeQuality\Rector\ClassMethod\ExplicitReturnNullRector;
use Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodeQuality\Rector\FuncCall\ChangeArrayPushToArrayAssignRector;
use Rector\CodeQuality\Rector\FuncCall\CompactToVariablesRector;
use Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector;
use Rector\CodeQuality\Rector\If_\ArrayExplicitBoolCompareRector;
use Rector\CodeQuality\Rector\If_\CompleteMissingIfElseBracketRector;
use Rector\CodeQuality\Rector\Include_\AbsolutizeRequireAndIncludePathRector;
use Rector\CodeQuality\Rector\Isset_\IssetOnPropertyObjectToPropertyExistsRector;
use Rector\CodeQuality\Rector\Ternary\NumberCompareToMaxFuncCallRector;
use Rector\CodingStyle\Rector\ClassLike\NewlineBetweenClassLikeStmtsRector;
use Rector\CodingStyle\Rector\ClassMethod\MakeInheritedMethodVisibilitySameAsParentRector;
use Rector\CodingStyle\Rector\ClassMethod\NewlineBeforeNewAssignSetRector;
use Rector\CodingStyle\Rector\FuncCall\StrictArraySearchRector;
use Rector\CodingStyle\Rector\FuncCall\StrictInArrayRector;
use Rector\CodingStyle\Rector\Stmt\NewlineAfterStatementRector;
use Rector\CodingStyle\Rector\String_\UseClassKeywordForClassNameResolutionRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Assign\RemoveDoubleAssignRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveReturnTagIncompatibleWithNativeTypeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPrivateMethodParameterRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessUnionReturnDocblockRector;
use Rector\DeadCode\Rector\Expression\SimplifyMirrorAssignRector;
use Rector\DeadCode\Rector\If_\RemoveAlwaysTrueIfConditionRector;
use Rector\DeadCode\Rector\If_\RemoveOverriddenAssignBeforeIfElseRector;
use Rector\DeadCode\Rector\If_\RemoveUnusedNonEmptyArrayBeforeForeachRector;
use Rector\DeadCode\Rector\If_\UnwrapFutureCompatibleIfPhpVersionRector;
use Rector\DeadCode\Rector\Plus\RemoveDeadZeroAndOneOperationRector;
use Rector\DeadCode\Rector\PropertyProperty\RemoveNullPropertyInitializationRector;
use Rector\DeadCode\Rector\Property\RemoveDefaultValueFromAssignedPropertyRector;
use Rector\DeadCode\Rector\Stmt\RemoveUnreachableStatementRector;
use Rector\DeadCode\Rector\Ternary\RemoveUselessTernaryRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\AddInstanceofAssertForNullableArgumentRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\AddInstanceofAssertForNullableInstanceRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\AddKeysExistsAssertForKeyUseRector;
use Rector\PHPUnit\CodeQuality\Rector\ClassMethod\DataProviderArrayItemsNewLinedRector;
use Rector\PHPUnit\CodeQuality\Rector\Class_\YieldDataProviderRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertCompareOnCountableWithMethodToAssertCountRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEmptyNullableObjectToAssertInstanceofRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsOrAssertSameFloatParameterToSpecificMethodsTypeRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\StringCastAssertStringContainsStringRector;
use Rector\PHPUnit\CodeQuality\Rector\StmtsAwareInterface\DeclareStrictTypesTestsRector;
use Rector\PHPUnit\PHPUnit100\Rector\Class_\ParentTestClassConstructorRector;
use Rector\PHPUnit\PHPUnit60\Rector\ClassMethod\AddDoesNotPerformAssertionToNonAssertingTestRector;
use Rector\Php74\Rector\StaticCall\ExportToReflectionFunctionRector;
use Rector\Privatization\Rector\Class_\FinalizeTestCaseClassRector;
use Rector\Privatization\Rector\Property\PrivatizeFinalClassPropertyRector;
use Rector\Symfony\Symfony42\Rector\New_\StringToArrayArgumentProcessRector;
use Rector\Transform\Rector\FuncCall\FuncCallToConstFetchRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\DocblockGetterReturnArrayFromPropertyDocblockVarRector;
use Rector\TypeDeclarationDocblocks\Rector\ClassMethod\DocblockReturnArrayFromDirectArrayInstanceRector;
use Rector\TypeDeclarationDocblocks\Rector\Class_\AddVarArrayDocblockFromDimFetchAssignRector;
use Rector\TypeDeclarationDocblocks\Rector\Class_\DocblockVarArrayFromPropertyDefaultsRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddParamFromDimFetchKeyUseRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromStrictTypedCallRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnUnionTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\StrictArrayParamDimFetchRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureNeverReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayAnyAllClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\FunctionLike\AddClosureParamTypeForArrayMapRector;
use Rector\TypeDeclaration\Rector\Property\TypedPropertyFromStrictConstructorRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/LibreNMS',
        __DIR__ . '/app',
        __DIR__ . '/bootstrap',
        __DIR__ . '/config',
        __DIR__ . '/database',
        __DIR__ . '/html',
        __DIR__ . '/includes',
        __DIR__ . '/lang',
        __DIR__ . '/resources',
        __DIR__ . '/routes',
        __DIR__ . '/scripts',
        __DIR__ . '/tests',
    ])
    ->withRootFiles()
    ->withSkip([
        __DIR__ . '/bootstrap/cache',
        // must stay parseable on old PHP so users can be told to switch to a legacy branch
        __DIR__ . '/daily.php',
        __DIR__ . '/validate.php',
        ExportToReflectionFunctionRector::class => [
            __DIR__ . '/app/Http/Controllers/Table/Traits/SensorTrait.php', // Rector trait parent bug
        ],
        DeclareStrictTypesTestsRector::class => [
            __DIR__ . '/tests/Unit/FunctionsTest.php', // testNumberAsUnsigned() passes a numeric string on purpose
        ],
        RemoveUnusedPrivateMethodParameterRector::class => [
            __DIR__ . '/app/ConfigRepository.php', // $config is used by the included config.php
            __DIR__ . '/tests/Feature/GraphAuthorizationTest.php', // $vars is used by the required auth.inc.php
        ],
        RemoveDefaultValueFromAssignedPropertyRector::class => [
            __DIR__ . '/app/Plugins/PluginManager.php', // readonly $hooks would be narrowed by PHPStan to Collection<never, never>
        ],
        ReturnTypeFromStrictTypedCallRector::class => [
            __DIR__ . '/app/Models/AlertSchedule.php', // Larastan reads the accessor return type as the type writable to the attribute
        ],
        ReturnUnionTypeRector::class => [
            __DIR__ . '/app/Models/AlertSchedule.php', // Larastan reads the accessor return type as the type writable to the attribute
        ],
        AddArrowFunctionReturnTypeRector::class => [
            __DIR__ . '/LibreNMS/RRD/Backend/PhpRrd.php', // rrd_xport() returns false on error, its stub says array
        ],
        DocblockReturnArrayFromDirectArrayInstanceRector::class => [
            __DIR__ . '/LibreNMS/Util/Number.php', // fillMissingRatio() values are stored in int casted model attributes
        ],
        AbsolutizeRequireAndIncludePathRector::class, // includes are relative to the install dir, not to the including file
        IssetOnPropertyObjectToPropertyExistsRector::class, // isset() also guards properties that are unset() or not initialized yet
        StrictArraySearchRector::class, // config, request and SNMP values are strings, compared with int ids
        StrictArrayParamDimFetchRector::class, // public methods and functions can be called with other types than array
        AddParamFromDimFetchKeyUseRector::class, // callers pass null, e.g. an empty ifType
        AddKeysExistsAssertForKeyUseRector::class, // doubles the asserts, a missing key fails the test already
        DataProviderArrayItemsNewLinedRector::class, // formatting is up to Pint
        StringToArrayArgumentProcessRector::class => [
            __DIR__ . '/LibreNMS/Util/CiHelper.php', // Snmpsim has its own constructor, first argument is an IP
            __DIR__ . '/LibreNMS/Util/Snmpsim.php', // getVenvPath() takes a string
        ],
        ParentTestClassConstructorRector::class => [
            __DIR__ . '/tests/Feature/Commands/TestConfigCommands.php', // test case, only without the Test suffix
            __DIR__ . '/tests/Feature/TestScheduledMaintenance.php', // test case, only without the Test suffix
        ],
        RemoveDoubleAssignRector::class => [
            __DIR__ . '/LibreNMS/OS/Voss.php',
            __DIR__ . '/includes/discovery/sensors/temperature/f5.inc.php',
            __DIR__ . '/LibreNMS/OS/WisBridge.php', // overridden OIDs are kept as documentation
        ],
        RemoveNullPropertyInitializationRector::class => [
            __DIR__ . '/app/Models/BillPortCounter.php', // null overrides the parent $primaryKey = 'id'
        ],
        DocblockGetterReturnArrayFromPropertyDocblockVarRector::class => [
            __DIR__ . '/LibreNMS/Data/Source/Snmp/SnmpResponse.php', // callers pass the values to int and float params
        ],
        NewlineAfterStatementRector::class, // formatting is up to Pint
        NewlineBetweenClassLikeStmtsRector::class, // formatting is up to Pint
        NewlineBeforeNewAssignSetRector::class, // formatting is up to Pint
        YieldDataProviderRector::class, // data providers return arrays here
        LocallyCalledStaticMethodToNonStaticRector::class, // static methods stay static
        StrictInArrayRector::class, // config, request and SNMP values are strings, compared with ints
        RemoveAlwaysTrueIfConditionRector::class, // legacy includes set variables the analysis cannot see
        RemoveUnreachableStatementRector::class, // legacy includes set variables the analysis cannot see
        UnwrapFutureCompatibleIfPhpVersionRector::class, // the PHP version check must run on old PHP
        SimplifyMirrorAssignRector::class, // assigning a cast value back is what the test checks
        ThrowWithPreviousExceptionRector::class => [
            __DIR__ . '/LibreNMS/Data/Store/Rrd.php', // passes previous as a named argument already
            __DIR__ . '/database/migrations/2026_10_20_000000_split_snmp_secrets.php', // passes previous as a named argument already
        ],

        // not applied yet, to be enabled one by one
        AddArrayAnyAllClosureParamTypeRector::class,
        AddClosureNeverReturnTypeRector::class,
        AddClosureParamTypeForArrayMapRector::class,
        AddDoesNotPerformAssertionToNonAssertingTestRector::class,
        AddInstanceofAssertForNullableArgumentRector::class,
        AddInstanceofAssertForNullableInstanceRector::class,
        AddVarArrayDocblockFromDimFetchAssignRector::class,
        ArrayExplicitBoolCompareRector::class,
        AssertCompareOnCountableWithMethodToAssertCountRector::class,
        AssertEmptyNullableObjectToAssertInstanceofRector::class,
        AssertEqualsOrAssertSameFloatParameterToSpecificMethodsTypeRector::class,
        ChangeArrayPushToArrayAssignRector::class,
        CompactToVariablesRector::class,
        CompleteMissingIfElseBracketRector::class,
        DocblockVarArrayFromPropertyDefaultsRector::class,
        ExplicitReturnNullRector::class,
        FinalizeTestCaseClassRector::class,
        FuncCallToConstFetchRector::class,
        MakeInheritedMethodVisibilitySameAsParentRector::class,
        NumberCompareToMaxFuncCallRector::class,
        PrivatizeFinalClassPropertyRector::class,
        RemoveDeadZeroAndOneOperationRector::class,
        RemoveEmptyClassMethodRector::class,
        RemoveOverriddenAssignBeforeIfElseRector::class,
        RemoveReturnTagIncompatibleWithNativeTypeRector::class,
        RemoveUnusedNonEmptyArrayBeforeForeachRector::class,
        RemoveUselessTernaryRector::class,
        RemoveUselessUnionReturnDocblockRector::class,
        SafeDeclareStrictTypesRector::class,
        SimplifyEmptyCheckOnEmptyArrayRector::class,
        SortCallLikeNamedArgsRector::class,
        StringCastAssertStringContainsStringRector::class,
        TypedPropertyFromStrictConstructorRector::class,
        UseClassKeywordForClassNameResolutionRector::class,
    ])
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        phpunitCodeQuality: true,
        phpunitNarrowAsserts: true,
        phpunitMockToStub: true,
    )
    ->withComposerBased()
    ->withAttributesSets();
